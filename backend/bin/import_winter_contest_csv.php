<?php
declare(strict_types=1);
require_once __DIR__.'/../app/bootstrap.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if($argc<2){fwrite(STDERR,"Usage: php import_winter_contest_csv.php <export.csv> [--apply --allow-contest-import]\n");exit(2);}
$path=$argv[1];$apply=in_array('--apply',$argv,true);$allowImport=in_array('--allow-contest-import',$argv,true);
if($apply&&!$allowImport){fwrite(STDERR,"Contest history import is disabled by default. This project starts with an empty contest history.\n");exit(2);}
if(!is_file($path)||!is_readable($path)){fwrite(STDERR,"CSV file is not readable.\n");exit(2);}
$fh=fopen($path,'r');$headers=fgetcsv($fh);
if(!$headers){fwrite(STDERR,"CSV is empty.\n");exit(2);}
$normalize=static fn($v)=>preg_replace('/[^a-z0-9]/','',strtolower(trim((string)$v)));
$map=[];foreach($headers as $i=>$header)$map[$normalize($header)]=$i;
$aliases=[
 'signature'=>['signature','name','author','подпись','имя'],
 'wish'=>['wish','letter','пожелание','желание'],
 'lesson'=>['lesson','lessonidea','идеяурока','урок'],
 'tree'=>['treetype','tree','типёлки','типдерева'],
 'date'=>['date','createdat','дата'],
 'x'=>['x','mapx','координатаx'],
 'y'=>['y','mapy','координатаy']
];
$columns=[];foreach($aliases as $key=>$names){foreach($names as $name){$n=$normalize($name);if(array_key_exists($n,$map)){$columns[$key]=$map[$n];break;}}}
$missing=array_diff(array_keys($aliases),array_keys($columns));if($missing){fwrite(STDERR,"Missing CSV columns: ".implode(', ',$missing)."\n");exit(2);}
$seen=[];$valid=[];$skipped=0;$rowNo=1;
while(($row=fgetcsv($fh))!==false){$rowNo++;$get=static fn($key)=>trim((string)($row[$columns[$key]]??''));$signature=$get('signature');$wish=$get('wish');$lesson=$get('lesson');$tree=$get('tree');$date=$get('date');$x=$get('x');$y=$get('y');
 $key=mb_strtolower($signature);
 if($signature===''||mb_strlen($signature)>40||$wish===''||mb_strlen($wish)>1200||$lesson===''||mb_strlen($lesson)>800||!in_array($tree,['pine','bauble','magic','snowy','cute','letter'],true)||!is_numeric($x)||!is_numeric($y)||(float)$x<100||(float)$x>4000||(float)$y<1140||(float)$y>2320||isset($seen[$key])){$skipped++;continue;}
 $seen[$key]=true;$valid[]=['signature'=>$signature,'normalized'=>$key,'wish'=>$wish,'lesson'=>$lesson,'tree'=>$tree,'date'=>$date!==''?mb_substr($date,0,64):gmdate('c'),'x'=>(float)$x,'y'=>(float)$y];
}
fclose($fh);
$existing=0;$inserted=0;
foreach($valid as $item){$q=db()->prepare('SELECT id FROM contest_wishes WHERE signature_normalized=? LIMIT 1');$q->execute([$item['normalized']]);if($q->fetch()){$existing++;continue;}
 if($apply){$id=uuid();db()->prepare('INSERT INTO contest_wishes(id,signature,signature_normalized,wish,lesson_idea,tree_type,display_date,map_x,map_y,consented_at,is_public) VALUES(?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6),1)')
 ->execute([$id,$item['signature'],$item['normalized'],$item['wish'],$item['lesson'],$item['tree'],$item['date'],$item['x'],$item['y']]);}
 $inserted++;
}
echo ($apply?"Applied":"Dry run").": valid new rows={$inserted}, already present={$existing}, skipped={$skipped}.\n";
if(!$apply)echo "No database rows were changed. Add --apply only after checking the report. This importer assumes legacy submissions were collected through the old form with its required consent checkbox.\n";
