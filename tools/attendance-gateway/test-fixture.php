<?php
declare(strict_types=1);
require __DIR__.'/HikvisionEvent.php';
function check(bool $value):void {if(!$value)throw new RuntimeException('Fixture assertion failed');}
$row=['major'=>5,'minor'=>75,'serialNo'=>781,'employeeNoString'=>'001001','time'=>'2026-12-30T10:00:05+05:00','attendanceStatus'=>'checkIn'];
$event=blueposHikvisionEvent($row,'fixture-device');
check($event['employee_device_id']==='001001');
check($event['occurred_at']==='2026-12-30T05:00:05+00:00');
check($event['direction']==='in');
check($event===blueposHikvisionEvent($row,'fixture-device'));
$row['attendanceStatus']='checkOut';check(blueposHikvisionEvent($row,'fixture-device')['direction']==='out');
unset($row['attendanceStatus']);check(blueposHikvisionEvent($row,'fixture-device')['direction']==='unknown');
$row['minor']=76;check(blueposHikvisionEvent($row,'fixture-device')===null);
$row['minor']=38;$row['serialNo']=0;
try{blueposHikvisionEvent($row,'fixture-device');throw new LogicException('Missing rejection');}catch(RuntimeException){}
echo "Hikvision normalization fixture passed (8 assertions).\n";
