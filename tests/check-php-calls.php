<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Alan Johnson
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Lightweight static check for calls to missing application methods, classes and constants.
$root = dirname(__DIR__);
chdir($root);
require $root . '/tests/bootstrap.php';
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

$parser = (new PhpParser\ParserFactory())->createForNewestSupportedVersion();
$files = array_slice($argv, 1);
if (!$files) {
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator('lib', FilesystemIterator::SKIP_DOTS)) as $f) {
		if ($f->getExtension() === 'php') {
			$files[] = $f->getPathname();
		}
	}
	sort($files);
}
$find = new PhpParser\NodeFinder();
$builtins = ['int','string','array','bool','float','mixed','void','null','iterable','callable','object','self','static','parent','false','true','never'];
$issues = []; $checked = 0; $unknown = [];

function existsClass(?string $c): bool {
  if (!$c) return false;
  try { return class_exists($c) || interface_exists($c) || trait_exists($c); } catch (Throwable $e) { return false; }
}
function typeName($t, ?string $self): ?string {
  if ($t instanceof PhpParser\Node\Name) {
    $n = $t->toString();
  } elseif ($t instanceof PhpParser\Node\NullableType) {
    return typeName($t->type, $self);
  } elseif ($t instanceof PhpParser\Node\UnionType) {
    $ts = array_values(array_filter($t->types, fn($x) => !($x instanceof PhpParser\Node\Identifier && strtolower($x->toString()) === 'null')));
    return count($ts) === 1 ? typeName($ts[0], $self) : null;
  } elseif ($t instanceof PhpParser\Node\Identifier) {
    $n = $t->toString();
  } else return null;
  if (in_array(strtolower($n), ['self','static'])) return $self;
  return existsClass($n) ? $n : null;
}
function reflType(?ReflectionType $t, ?string $self): ?string {
  if ($t instanceof ReflectionUnionType) {
    $ts = array_values(array_filter($t->getTypes(), fn($x) => $x->getName() !== 'null'));
    return count($ts) === 1 ? reflType($ts[0], $self) : null;
  }
  if ($t instanceof ReflectionNamedType && !$t->isBuiltin()) {
    $n = $t->getName();
    if (in_array(strtolower($n), ['self','static'])) return $self;
    if (strtolower($n) === 'parent' && $self) { $p = get_parent_class($self); return $p ?: null; }
    return existsClass($n) ? $n : null;
  }
  return null;
}
function addIssue(string $file, Node $n, string $msg): void {
 global $issues;
 $issues[$file.':'.$n->getStartLine().': '.$msg] = $n->getStartLine();
}
function checkMethod(?string $c, $name, ?string $self, string $file, Node $n, bool $static): ?string {
 global $checked;
 if (!$c || !existsClass($c)) return null;
 if ($name instanceof Node\Identifier) $name = $name->toString();
 if (!is_string($name)) return null;
 $checked++;
 try {
  if (!method_exists($c, $name)) {
    $magic = $static ? '__callStatic' : '__call';
    if (!method_exists($c, $magic)) addIssue($file,$n,"undefined method $c::$name()");
    return null;
  }
  $m = new ReflectionMethod($c,$name);
  if (!$m->isPublic() && $m->getDeclaringClass()->getName() !== $self) {
    $ok = false;
    if ($self && existsClass($self)) {
      $ok = is_subclass_of($self,$m->getDeclaringClass()->getName()) || is_subclass_of($m->getDeclaringClass()->getName(),$self);
      if ($m->isPrivate()) $ok=false;
    }
    if (!$ok) addIssue($file,$n,"nonpublic method $c::$name()");
  }
  if ($static && !$m->isStatic() && $name !== '__construct') addIssue($file,$n,"static call to instance method $c::$name()");
  if (!$static && $m->isStatic()) addIssue($file,$n,"instance call to static method $c::$name()");
  checkArgs($m,$n,$file,"$c::$name");
  if (strtolower($n->name instanceof Node\Identifier ? $n->name->toString() : '') === '') {}
  $rt=$m->getReturnType();
  return reflType($rt,$c);
 } catch(Throwable $e) { addIssue($file,$n,'reflection error '.$e->getMessage()); return null; }
}
function checkArgs(ReflectionFunctionAbstract $m, Node $n, string $file, string $label): void {
 if (!isset($n->args)) return;
 if ($n instanceof Expr\MethodCall || $n instanceof Expr\NullsafeMethodCall || $n instanceof Expr\StaticCall || $n instanceof Expr\New_ || $n instanceof Expr\FuncCall) {
   if ($n->isFirstClassCallable()) return;
 } 
 $args=$n->args;
 $count=0; $named=[];
 foreach($args as $a) {
   if ($a->unpack) return;
   if ($a instanceof PhpParser\Node\Arg && $a->name) $named[]=$a->name->toString();
   else $count++;
 }
 $params=$m->getParameters();
 foreach($named as $nm) {
   $found=false;
   foreach($params as $p) if($p->getName()===$nm || $p->isVariadic()) $found=true;
   if(!$found && $m->isInternal()) continue;
   if(!$found) addIssue($file,$n,"unknown named argument $nm for $label");
 }
 if ($count > count($params) && !($params && end($params)->isVariadic())) {
   if(!$m->isInternal()) addIssue($file,$n,"too many arguments for $label: $count > ".count($params));
 }
 foreach($params as $i=>$p) {
   if ($i >= $count && !$p->isOptional() && !in_array($p->getName(),$named,true)) {
      addIssue($file,$n,"missing argument {$p->getName()} for $label");
   }
 }
}
function infer($e, ?string $self, array &$vars, string $file, bool $report=false): ?string {
 global $unknown;
 if ($e instanceof Expr\Variable && is_string($e->name)) {
   if ($e->name === 'this') return $self;
   return $vars[$e->name] ?? null;
 }
 if ($e instanceof Expr\New_) {
   $c=null;
   if ($e->class instanceof PhpParser\Node\Name) {
     $c=typeName($e->class,$self);
     $raw=$e->class->toString();
     if ($report && !$c && (str_starts_with($raw,'OCA\\MaintenanceTracker\\') || str_starts_with($raw,'OCP\\'))) addIssue($file,$e,"undefined class $raw");
   }
   if ($report && $c) {
     try {
       $r=new ReflectionClass($c);
       if ($r->isInterface() || $r->isAbstract()) addIssue($file,$e,"instantiating abstract $c");
       elseif ($r->getConstructor()) checkArgs($r->getConstructor(),$e,$file,"new $c");
     } catch(Throwable $x) {}
   }
   return $c;
 }
 if ($e instanceof Expr\MethodCall || $e instanceof Expr\NullsafeMethodCall || $e instanceof Expr\StaticCall) {
   $static=$e instanceof Expr\StaticCall;
   if ($static) {
     if ($e->class instanceof PhpParser\Node\Name) {
       $raw=$e->class->toString();
       if (strtolower($raw)==='parent') $c=$self ? (get_parent_class($self) ?: null) : null;
       else $c=typeName($e->class,$self);
       if ($report && !$c && (str_starts_with($raw,'OCA\\MaintenanceTracker\\') || str_starts_with($raw,'OCP\\'))) addIssue($file,$e,"undefined class $raw");
     } else $c=infer($e->class,$self,$vars,$file);
   } else $c=infer($e->var,$self,$vars,$file);
   if ($report) return checkMethod($c,$e->name,$self,$file,$e,$static);
   $nm=$e->name instanceof PhpParser\Node\Identifier ? $e->name->toString() : null;
   if ($c && $nm && method_exists($c,$nm)) {
     try { return reflType((new ReflectionMethod($c,$nm))->getReturnType(),$c); } catch(Throwable $x) {return null;}
   }
   return null;
 }
 if ($e instanceof Expr\PropertyFetch || $e instanceof Expr\NullsafePropertyFetch) {
   $c=infer($e->var,$self,$vars,$file);
   if (!$c || !($e->name instanceof PhpParser\Node\Identifier)) return null;
   $nm=$e->name->toString();
   try {
     $r=new ReflectionClass($c);
     if ($r->hasProperty($nm)) {
       $p=$r->getProperty($nm);
       if ($report && !$p->isPublic() && $p->getDeclaringClass()->getName()!==$self && !($self && !$p->isPrivate() && is_subclass_of($self,$c))) addIssue($file,$e,"nonpublic property $c::\$$nm");
       return reflType($p->getType(),$c);
     }
     if ($report && !$r->hasMethod('__get') && !$r->isInterface()) addIssue($file,$e,"undefined property $c::\$$nm");
   } catch(Throwable $x) {}
   return null;
 }
 if ($e instanceof Expr\Assign) return infer($e->expr,$self,$vars,$file);
 if ($e instanceof Expr\Clone_) return infer($e->expr,$self,$vars,$file);
 return null;
}

foreach($files as $file) {
 if (!str_ends_with($file,'.php') || !is_file($file)) continue;
 $ast=$parser->parse(file_get_contents($file));
 $traverser=new PhpParser\NodeTraverser();
 $traverser->addVisitor(new PhpParser\NodeVisitor\NameResolver());
 $ast=$traverser->traverse($ast);
 $classes=array_merge($find->findInstanceOf($ast,Stmt\Class_::class),$find->findInstanceOf($ast,Stmt\Trait_::class),$find->findInstanceOf($ast,Stmt\Interface_::class));
 foreach($classes as $cl) {
   $self=$cl->namespacedName ? $cl->namespacedName->toString() : null;
   if ($cl instanceof Stmt\Trait_) continue;
   if (!$self || !existsClass($self)) { if ($self && !str_starts_with($file, "lib/Command/")) { fwrite(STDERR, "Cannot load class for " . $file . ": " . $self . PHP_EOL); exit(1); } continue; }
   $funcs=$find->findInstanceOf($cl,Stmt\ClassMethod::class);
   foreach($funcs as $fn) {
     $vars=[];
     $collect=array_merge([$fn],$find->findInstanceOf($fn,Expr\Closure::class),$find->findInstanceOf($fn,Expr\ArrowFunction::class));
     foreach($collect as $f) foreach($f->params as $p) {
       $t=typeName($p->type,$self);
       if($t) {
         $v=$p->var->name;
         if(array_key_exists($v,$vars) && $vars[$v]!==$t) $vars[$v]=null;
         else $vars[$v]=$t;
       }
     }
     for($i=0;$i<3;$i++) {
       $assign=$find->findInstanceOf($fn,Expr\Assign::class);
       foreach($assign as $a) {
         if($a->var instanceof Expr\Variable && is_string($a->var->name)) {
           $v=$a->var->name; $t=infer($a->expr,$self,$vars,$file);
           if($t) {
             if(array_key_exists($v,$vars) && $vars[$v]!==$t) {
               // keep existing inferred type only if compatible? mark conflict separately below
             }
             if(!array_key_exists($v,$vars)) $vars[$v]=$t;
             elseif($vars[$v]!==$t && $vars[$v]!==null) $vars['__conflict_'.$v]=1;
           }
         }
       }
       foreach($find->findInstanceOf($fn,Stmt\Catch_::class) as $ct) {
         if($ct->var && count($ct->types)===1 && existsClass($ct->types[0]->toString())) $vars[$ct->var->name]=$ct->types[0]->toString();
       }
     }
     foreach(array_keys($vars) as $k) if(str_starts_with($k,'__conflict_')) unset($vars[substr($k,11)]);
     $nodes=$find->find($fn,fn($n)=>$n instanceof Expr\MethodCall || $n instanceof Expr\NullsafeMethodCall || $n instanceof Expr\StaticCall || $n instanceof Expr\New_ || $n instanceof Expr\PropertyFetch || $n instanceof Expr\NullsafePropertyFetch || $n instanceof Expr\ClassConstFetch || $n instanceof Expr\FuncCall);
     foreach($nodes as $nd) {
       if($nd instanceof Expr\ClassConstFetch) {
         if($nd->class instanceof PhpParser\Node\Name && $nd->name instanceof PhpParser\Node\Identifier && strtolower($nd->name->toString())!=='class') {
           $c=typeName($nd->class,$self);
           if($c && !(new ReflectionClass($c))->hasConstant($nd->name->toString())) addIssue($file,$nd,"undefined constant $c::".$nd->name->toString());
         }
       } elseif($nd instanceof Expr\FuncCall) {
         if($nd->name instanceof PhpParser\Node\Name) {
           $nm=$nd->name->toString();
           if(!function_exists($nm)) {
             // fallback to global name
             $parts=explode('\\',$nm); $short=end($parts);
             if(!(!$nd->name->isFullyQualified() && !str_contains($nd->name->getAttribute('originalName') ?? '','\\') && function_exists($short))) {
               $orig=$nd->name->getAttribute('originalName');
               if(!($orig && !$orig->isQualified() && function_exists($short))) addIssue($file,$nd,"undefined function $nm");
             }
           }
         }
       } else infer($nd,$self,$vars,$file,true);
     }
   }
 }
}
ksort($issues,SORT_NATURAL);
$failures = [];
foreach ($issues as $msg => $line) {
	if (preg_match('/: (undefined method|undefined class|undefined constant|missing argument|too many arguments for|unknown named argument|instantiating abstract) .*OCA\\\\MaintenanceTracker\\\\/', $msg)) {
		$failures[] = $msg;
	}
}
foreach ($issues as $msg => $line) { if (str_contains($msg, "Cannot load class for")) { $failures[] = $msg; } }
if ($failures !== []) {
	fwrite(STDERR, implode("\n", $failures) . "\n");
	exit(1);
}
echo "Checked $checked method calls; no invalid application calls found.\n";
