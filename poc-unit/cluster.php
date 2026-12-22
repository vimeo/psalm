<?php
ini_set("memory_limit", "-1"); // which reads does an isolated unit make that the forward run does not, and in which units
[$a,$b]=[$argv[1],$argv[2]]; $kind=$argv[3]??'reads'; $by=[];
foreach (file("$a/units.jsonl") as $l) { [$u]=json_decode($l,true); $f=md5($u).'.gz'; if(!is_file("$b/$f")) continue;
 $x=json_decode(gzuncompress(file_get_contents("$a/$f")),true)[$kind]??[]; $y=json_decode(gzuncompress(file_get_contents("$b/$f")),true)[$kind]??[];
 foreach (array_diff($y,$x) as $e) $by['+ '.$e][]=basename($u); foreach (array_diff($x,$y) as $e) $by['- '.$e][]=basename($u);}
uasort($by, fn($p,$q)=>count($q)<=>count($p)); $i=0; printf("%d distinct\n",count($by));
foreach($by as $e=>$us){ printf("%4d %s   (%s)\n",count($us),substr($e,0,200),implode(',',array_slice($us,0,3))); if(++$i>=($argv[4]??25))break;}
