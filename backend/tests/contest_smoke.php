<?php
declare(strict_types=1);
require_once __DIR__.'/../app/bootstrap.php';
function contestRequest(string $method,?array $body=null):array {
    $ch=curl_init('http://127.0.0.1:8080/api/contest.php?action=list');
    $opts=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_TIMEOUT=>15];
    if($body!==null){$opts[CURLOPT_HTTPHEADER]=['Content-Type: application/json'];$opts[CURLOPT_POSTFIELDS]=json_encode($body,JSON_UNESCAPED_UNICODE);}
    curl_setopt_array($ch,$opts);$raw=curl_exec($ch);
    if($raw===false)throw new RuntimeException(curl_error($ch));
    $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);$data=json_decode($raw,true);
    if(!is_array($data))throw new RuntimeException('Contest API returned invalid JSON.');
    return ['status'=>$status,'data'=>$data];
}
$before=contestRequest('GET');
if($before['status']!==200||!is_array($before['data']))throw new RuntimeException('Contest list endpoint failed.');
$payload=['action'=>'submit','signature'=>'CI-Wish-'.bin2hex(random_bytes(4)),'wish'=>'A kind wish for everyone.','lesson'=>'A creative winter English lesson.','treeType'=>'pine','date'=>gmdate('c'),'x'=>800,'y'=>1500,'consent'=>true];
$created=contestRequest('POST',$payload);
if($created['status']!==200||!($created['data']['success']??false))throw new RuntimeException('Contest submission failed.');
$after=contestRequest('GET');$found=false;
foreach($after['data'] as $entry)if(($entry['signature']??'')===$payload['signature'])$found=true;
if(!$found)throw new RuntimeException('Submitted contest wish was not returned by list endpoint.');
$denied=contestRequest('POST',array_merge($payload,['signature'=>'No-Consent-'.bin2hex(random_bytes(4)),'consent'=>false]));
if($denied['status']!==400)throw new RuntimeException('Contest endpoint accepted a submission without consent.');
echo "Contest API smoke test passed.\n";
