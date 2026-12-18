<?php
declare(strict_types=1);
require_once __DIR__.'/../../app/bootstrap.php';
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') { http_response_code(204); exit; }
    if (appConfig()['env'] === 'production' && (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off')) {
        jsonResponse(['success'=>false,'error'=>'HTTPS required'],400);
    }
    $method=$_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method==='GET') {
        if ((string)($_GET['action'] ?? 'list')!=='list') jsonResponse(['success'=>false,'error'=>'Unknown action'],404);
        $q=db()->prepare('SELECT signature,wish,lesson_idea AS lesson,tree_type AS treeType,display_date AS date,map_x AS x,map_y AS y
            FROM contest_wishes WHERE is_public=1 ORDER BY created_at,id');
        $q->execute(); jsonResponse($q->fetchAll());
    }
    if ($method!=='POST') jsonResponse(['success'=>false,'error'=>'Method not allowed'],405);
    $data=requestData();
    if (($data['action'] ?? 'submit')!=='submit') jsonResponse(['success'=>false,'error'=>'Unknown action'],404);
    $signature=trim((string)($data['signature'] ?? ''));
    $wish=trim((string)($data['wish'] ?? ''));
    $lesson=trim((string)($data['lesson'] ?? ''));
    $treeType=(string)($data['treeType'] ?? '');
    $consent=filter_var($data['consent'] ?? false,FILTER_VALIDATE_BOOLEAN);
    if (!$consent) jsonResponse(['success'=>false,'error'=>'Consent is required before submitting a wish.'],400);
    if ($signature==='' || mb_strlen($signature)>40 || $wish==='' || mb_strlen($wish)>1200 || $lesson==='' || mb_strlen($lesson)>800) {
        jsonResponse(['success'=>false,'error'=>'Please check the required fields and their length.'],400);
    }
    if (!in_array($treeType,['pine','bauble','magic','snowy','cute','letter'],true)) jsonResponse(['success'=>false,'error'=>'Choose a valid tree style.'],400);
    $x=is_numeric($data['x'] ?? null)?(float)$data['x']:0.0;
    $y=is_numeric($data['y'] ?? null)?(float)$data['y']:0.0;
    if ($x<100 || $x>4000 || $y<1140 || $y>2320) jsonResponse(['success'=>false,'error'=>'Invalid map position. Please submit again.'],400);
    $date=trim((string)($data['date'] ?? ''));
    if ($date==='' || mb_strlen($date)>64) $date=gmdate('c');
    $ip=(string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $ipHash=hash_hmac('sha256',$ip,appConfig()['key']);
    db()->beginTransaction();
    try {
        db()->prepare('INSERT IGNORE INTO contest_rate_limits(ip_hash,window_started_at,attempts) VALUES(?,UTC_TIMESTAMP(6),0)')->execute([$ipHash]);
        $q=db()->prepare('SELECT window_started_at,attempts FROM contest_rate_limits WHERE ip_hash=? FOR UPDATE');
        $q->execute([$ipHash]);$rate=$q->fetch();
        $attempts=(int)$rate['attempts'];
        if (strtotime((string)$rate['window_started_at'])<time()-3600) {
            $attempts=0;
            db()->prepare('UPDATE contest_rate_limits SET window_started_at=UTC_TIMESTAMP(6),attempts=0 WHERE ip_hash=?')->execute([$ipHash]);
        }
        if ($attempts>=5) { db()->rollBack(); jsonResponse(['success'=>false,'error'=>'Too many submissions. Please try again later.'],429); }
        db()->prepare('UPDATE contest_rate_limits SET attempts=attempts+1 WHERE ip_hash=?')->execute([$ipHash]);
        db()->prepare('INSERT INTO contest_wishes(id,signature,signature_normalized,wish,lesson_idea,tree_type,display_date,map_x,map_y,consented_at,is_public)
            VALUES(?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6),1)')
            ->execute([uuid(),$signature,mb_strtolower($signature),$wish,$lesson,$treeType,$date,$x,$y]);
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        if ((int)$e->getCode()===1062) jsonResponse(['success'=>false,'error'=>'This name is already used. Please choose another.'],409);
        throw $e;
    }
    jsonResponse(['success'=>true]);
} catch (Throwable $e) {
    error_log('Subtext contest API: '.$e->getMessage());
    jsonResponse(['success'=>false,'error'=>'Unable to process the contest request. Please try again.'],500);
}
