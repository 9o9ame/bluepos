<?php
declare(strict_types=1);

/** Successful authentication events only; vendor major 5/minor success codes.
 * Never infer IN/OUT from a reader number or an alternating scan.
 * https://open.hikvision.com/hardware/structures/NET_DVR_ACS_ALARM_INFO.html
 */
function blueposHikvisionEvent(array $row,string $serial):?array
{
    $success=[0x01,0x02,0x10,0x26,0x28,0x2b,0x2e,0x36,0x39,0x3c,0x3f,0x42,0x45,0x48,0x4b,0x4d];
    if ((int)($row['major']??0)!==5||!in_array((int)($row['minor']??0),$success,true)) return null;
    $person=$row['employeeNoString']??$row['employeeNo']??null;
    if ((!is_string($person)&&!is_int($person))||!preg_match('/^[A-Za-z0-9_.:@-]{1,80}$/D',(string)$person)) return null;
    $sequence=$row['serialNo']??null;
    $raw=$row['time']??null;
    if ((!is_int($sequence)&&!is_string($sequence))||!preg_match('/^[0-9]+$/D',(string)$sequence)||(int)$sequence<=0
        ||!is_string($raw)||!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D',$raw)) {
        throw new RuntimeException('Successful punch has no reliable sequence or timezone-aware timestamp.');
    }
    $date=new DateTimeImmutable($raw);
    $errors=DateTimeImmutable::getLastErrors();
    if($errors!==false&&($errors['warning_count']||$errors['error_count']))throw new RuntimeException('Invalid device event clock.');
    $timestamp=$date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:sP');
    $direction=match(strtolower((string)($row['attendanceStatus']??''))){
        'checkin'=>'in','checkout'=>'out',default=>'unknown',
    };
    return ['event_key'=>hash('sha256',json_encode([$serial,(string)$sequence,$timestamp,(string)$person,(int)$row['major'],(int)$row['minor']],JSON_THROW_ON_ERROR)),
        'employee_device_id'=>(string)$person,'occurred_at'=>$timestamp,'direction'=>$direction];
}
