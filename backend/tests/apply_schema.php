<?php
declare(strict_types=1);
if($argc!==2)throw new RuntimeException('Usage: php apply_schema.php <schema.sql>');
$sql=file_get_contents($argv[1]);
if($sql===false)throw new RuntimeException('Cannot read schema file.');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$conn=new mysqli(getenv('DB_HOST')?:'127.0.0.1',getenv('DB_USER')?:'root',getenv('DB_PASSWORD')?:'',getenv('DB_NAME')?:'',(int)(getenv('DB_PORT')?:3306));
$conn->set_charset('utf8mb4');
if(!$conn->multi_query($sql))throw new RuntimeException($conn->error);
do{
    if($result=$conn->store_result())$result->free();
    if(!$conn->more_results())break;
}while($conn->next_result());
if($conn->errno)throw new RuntimeException($conn->error);
echo "MySQL schema applied.\n";
