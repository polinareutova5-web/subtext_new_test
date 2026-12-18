<?php
declare(strict_types=1);

function zipContainsEntries(string $bytes, array $required): bool {
    if(!str_starts_with($bytes,"PK\\x03\\x04"))return false;
    $tailStart=max(0,strlen($bytes)-65557);
    $tail=substr($bytes,$tailStart);
    $eocdRelative=strrpos($tail,"PK\\x05\\x06");
    if($eocdRelative===false)return false;
    $eocdOffset=$tailStart+$eocdRelative;
    if(strlen($bytes)<$eocdOffset+22)return false;
    $eocd=unpack('Vsignature/vdisk/vdiskStart/ventriesDisk/ventriesTotal/VcentralSize/VcentralOffset/vcommentLength',substr($bytes,$eocdOffset,22));
    if(!$eocd || $eocd['disk']!==0 || $eocd['diskStart']!==0 || $eocd['entriesDisk']!==$eocd['entriesTotal'])return false;
    if($eocd['centralOffset']+$eocd['centralSize']>$eocdOffset)return false;
    $found=[];$offset=(int)$eocd['centralOffset'];
    for($i=0;$i<(int)$eocd['entriesTotal'];$i++){
        if(substr($bytes,$offset,4)!=="PK\\x01\\x02")return false;
        $entry=unpack('Vsignature/vmade/vneeded/vflags/vmethod/vmtime/vmdate/Vcrc/Vcompressed/Vuncompressed/vnameLength/vextraLength/vcommentLength/vdisk/vinternal/Vexternal/VlocalOffset',substr($bytes,$offset,46));
        if(!$entry || ($entry['flags']&1)!==0)return false;
        $name=substr($bytes,$offset+46,(int)$entry['nameLength']);
        $found[$name]=true;
        $offset+=46+(int)$entry['nameLength']+(int)$entry['extraLength']+(int)$entry['commentLength'];
    }
    foreach($required as $name)if(!isset($found[$name]))return false;
    return true;
}

function validHomeworkBytes(string $bytes, string $extension): bool {
    $head=substr($bytes,0,8);
    if($extension==='pdf')return str_starts_with($bytes,'%PDF-');
    if(in_array($extension,['jpg','jpeg'],true))return str_starts_with($bytes,"\\xFF\\xD8\\xFF");
    if($extension==='png')return $head==="\\x89PNG\\r\\n\\x1A\\n";
    if(in_array($extension,['doc','ppt'],true))return $head==="\\xD0\\xCF\\x11\\xE0\\xA1\\xB1\\x1A\\xE1";
    if($extension==='docx')return zipContainsEntries($bytes,['[Content_Types].xml','word/document.xml']);
    if($extension==='pptx')return zipContainsEntries($bytes,['[Content_Types].xml','ppt/presentation.xml']);
    return false;
}
