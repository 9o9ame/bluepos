<?php
declare(strict_types=1);

/** Run on the tenant's PC, in the same LAN as the Hikvision machine.
 * PHP CLI + cURL + SimpleXML. The only destination is explicitly configured
 * BluePOS; credentials never appear in console output or repository files.
 */
require __DIR__.'/HikvisionEvent.php';

function fail(string $message):never {throw new RuntimeException($message);}
function requestJson(string $url,?array $body=null,?array $auth=null,bool $device=false,?string $ca=null):array
{
    $ch=curl_init($url);
    $headers=['Accept: application/json, application/xml'];
    $options=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>25,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS];
    if($body!==null){$options[CURLOPT_POST]=true;$options[CURLOPT_POSTFIELDS]=json_encode($body,JSON_THROW_ON_ERROR);$headers[]='Content-Type: application/json';}
    if($device){$options[CURLOPT_HTTPAUTH]=CURLAUTH_DIGEST;$options[CURLOPT_USERPWD]=$auth['username'].':'.$auth['password'];}
    else $headers[]='Authorization: Bearer '.$auth['token'];
    if($ca!==null)$options[CURLOPT_CAINFO]=$ca;
    $options[CURLOPT_HTTPHEADER]=$headers;curl_setopt_array($ch,$options);
    $raw=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
    if(!is_string($raw)||$status<200||$status>=300) fail(($device?'Machine':'BluePOS').' request failed (HTTP '.$status.').');
    if(strlen($raw)>15000000)fail('Response exceeds safe size limit.');
    return ['raw'=>$raw,'json'=>json_decode($raw,true)];
}

function info(string $endpoint,array $auth,?string $ca):array
{
    $r=requestJson($endpoint.'/ISAPI/System/deviceInfo',null,$auth,true,$ca);
    $node=$r['json']['DeviceInfo']??$r['json'];
    if(is_array($node)){$model=$node['model']??null;$serial=$node['serialNumber']??null;}
    else{
        if(stripos($r['raw'],'<!DOCTYPE')!==false)fail('Unexpected device info XML.');
        $xml=@simplexml_load_string($r['raw'],SimpleXMLElement::class,LIBXML_NONET);
        $model=$xml!==false?(string)$xml->model:null;$serial=$xml!==false?(string)$xml->serialNumber:null;
    }
    if(!is_string($model)||trim($model)===''||strlen($model)>128||!is_string($serial)||trim($serial)===''||strlen($serial)>128)
        fail('Device did not return a verifiable model and serial number.');
    return ['model'=>trim($model),'serial'=>trim($serial)];
}

function syncWindow(string $machine,string $api,array $credentials,array $gateway,array $identity,int $start,int $end,?string $ca):array
{
    $offset=0;$search=bin2hex(random_bytes(12));$sent=0;$duplicates=0;$ignored=0;
    for($page=0;$page<1000;$page++){
        $body=['AcsEventCond'=>['searchID'=>$search,'searchResultPosition'=>$offset,'maxResults'=>30,
            'major'=>5,'minor'=>0,'startTime'=>gmdate('Y-m-d\TH:i:s+00:00',$start),'endTime'=>gmdate('Y-m-d\TH:i:s+00:00',$end)]];
        $result=requestJson($machine.'/ISAPI/AccessControl/AcsEvent?format=json',$body,$credentials,true,$ca)['json'];
        $data=$result['AcsEvent']??null;
        if(!is_array($data))fail('Unsupported ISAPI event response; cursor retained.');
        $state=$data['responseStatusStrg']??null;
        if(!in_array($state,['OK','MORE','NO MATCH'],true))fail('Unexpected ISAPI search status; cursor retained.');
        $records=$data['InfoList']??[];
        if(!is_array($records)||!array_is_list($records))fail('Unsupported event list; cursor retained.');
        if($state==='NO MATCH'&&count($records)!==0)fail('Inconsistent device response.');
        $events=[];
        foreach($records as $row){
            if(!is_array($row))fail('Invalid device record.');
            $event=blueposHikvisionEvent($row,$identity['serial']);
            if($event===null){$ignored++;continue;}
            $events[$event['event_key']]=$event;
        }
        if($events!==[]){
            // The server validates pairing/tenant entitlement every batch.
            $response=requestJson($api.'/events',['serial'=>$identity['serial'],'events'=>array_values($events)],$gateway)['json'];
            if(!is_array($response)||!isset($response['inserted'],$response['duplicates'])||
                (int)$response['inserted']+(int)$response['duplicates']!==count($events))
                fail('BluePOS did not acknowledge the exact batch; cursor retained.');
            $sent+=(int)$response['inserted'];$duplicates+=(int)$response['duplicates'];
        }
        $offset+=count($records);
        $total=$data['totalMatches']??null;
        if($state==='OK'||$state==='NO MATCH'){
            if(is_numeric($total)&&$offset<(int)$total)fail('Incomplete event page; cursor retained.');
            return [$sent,$duplicates,$ignored];
        }
        if(count($records)===0)fail('Non-advancing ISAPI page; cursor retained.');
        // Renew device-scoped server heartbeat every ten pages on long catchup.
        if($page%10===9)requestJson($api.'/heartbeat',['connection_ok'=>true]+$identity,$gateway);
    }
    fail('Event window too large; cursor retained. Use a shorter window.');
}

try {
    if(PHP_SAPI!=='cli'||!extension_loaded('curl')||!extension_loaded('simplexml'))fail('Run PHP CLI with curl and SimpleXML extensions.');
    $file=$argv[1]??null;
    if(!$file||!is_file($file))fail('Usage: php sync.php <private-config.json> [--once]');
    $file=realpath($file);
    if(str_starts_with(str_replace('\\','/',$file),str_replace('\\','/',realpath(__DIR__.'/../..')).'/'))fail('Keep the credential configuration outside the Git repository.');
    $raw=file_get_contents($file);
    $raw=str_starts_with($raw, "\xEF\xBB\xBF")?substr($raw,3):$raw;
    try{$cfg=json_decode($raw,true,512,JSON_THROW_ON_ERROR);}catch(JsonException){fail('Invalid or empty gateway JSON. Download a fresh configuration from Attendance Machine settings.');}
    if(!is_array($cfg))fail('Gateway JSON must be an object.');
    foreach(['server_url','device_ulid','gateway_token'] as $key){
        if(!isset($cfg[$key])||trim((string)$cfg[$key])==='')fail('Missing required configuration field: '.$key);
    }
    $server=rtrim($cfg['server_url'],'/');$url=parse_url($server);
    if(!is_array($url)||!isset($url['scheme'],$url['host'])||(isset($url['user'])||isset($url['pass'])||isset($url['query'])||isset($url['fragment']))||!empty($url['path'])
        ||($url['scheme']!=='https'&&!($url['scheme']==='http'&&in_array($url['host'],['localhost','127.0.0.1'],true))))
        fail('BluePOS server URL must be HTTPS, or localhost HTTP for local testing.');
    if(!preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/iD',$cfg['device_ulid'])||!preg_match('/^[a-f0-9]{64}$/D',$cfg['gateway_token']))fail('Invalid gateway pairing data.');
    $api=$server.'/api/attendance-gateway/'.$cfg['device_ulid'];
    $gateway=['token'=>$cfg['gateway_token']];
    $managed=($cfg['managed_configuration']??false)===true;
    if($managed){
        // Only the authenticated paired gateway can read its own server-managed machine settings.
        $download=requestJson($api.'/configuration',null,$gateway)['json'];
        if(!is_array($download))fail('Server-managed machine configuration unavailable. Configure the device in BluePOS.');
        foreach(['host','port','protocol','username','password'] as $key)$cfg[$key]=$download[$key]??null;
    }
    foreach(['host','port','protocol','username','password'] as $key)if(!isset($cfg[$key])||trim((string)$cfg[$key])==='')fail('Machine settings incomplete. Configure the machine username and password in BluePOS.');
    if(!preg_match('/^[A-Za-z0-9.-]{1,253}$/D',$cfg['host'])||!in_array($cfg['protocol'],['http','https'],true)
        ||filter_var($cfg['port'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]])===false)fail('Invalid machine connection settings.');
    $machine=$cfg['protocol'].'://'.$cfg['host'].':'.$cfg['port'];
    $credentials=['username'=>$cfg['username'],'password'=>$cfg['password']];
    $ca=$cfg['machine_ca_file']??null;if($ca!==null&&!is_file($ca))fail('Machine CA file is unavailable.');
    $cursorFile=$file.'.cursor.json';$lock=fopen($file.'.lock','c');
    if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))fail('This gateway configuration is already running.');
    // Default initial synchronization starts now; historical import is an
    // explicit local operator decision through start_at (timezone required).
    $originalStart=time();
    if(!empty($cfg['start_at'])){
        if(!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D',$cfg['start_at']))fail('start_at requires a timezone-aware ISO timestamp.');
        $originalStart=(new DateTimeImmutable($cfg['start_at']))->getTimestamp();
    }
    $cursor=$originalStart;
    if(is_file($cursorFile)){
        $state=json_decode(file_get_contents($cursorFile),true,512,JSON_THROW_ON_ERROR);
        if(($state['device_ulid']??null)!==$cfg['device_ulid']||!is_int($state['cursor']??null)||!is_int($state['initial_start']??null))fail('Cursor does not belong to this device.');
        $cursor=$state['cursor'];$originalStart=$state['initial_start'];
    }
    // Persist the initial boundary before a network attempt; a failed first
    // run must not skip the time window on process restart.
    $persist=function(int $point)use($cursorFile,$cfg,$originalStart):void{
        $tmp=$cursorFile.'.tmp';
        $written=file_put_contents($tmp,json_encode(['device_ulid'=>$cfg['device_ulid'],'cursor'=>$point,'initial_start'=>$originalStart],JSON_THROW_ON_ERROR),LOCK_EX);
        if($written===false||!rename($tmp,$cursorFile))fail('Cannot persist cursor; safe replay remains possible.');
    };
    $persist($cursor);
    $once=in_array('--once',$argv,true);
    $delay=max(15,min(300,(int)($cfg['poll_seconds']??30)));
    echo "BluePOS Attendance Gateway started. No biometric templates are transmitted.\n";
    do {
        try {
            try{$identity=info($machine,$credentials,$ca);}
            catch(Throwable $e){
                try{requestJson($api.'/heartbeat',['connection_ok'=>false],$gateway);}catch(Throwable){}
                throw $e;
            }
            requestJson($api.'/heartbeat',['connection_ok'=>true]+$identity,$gateway);
            $end=min(time(),$cursor+3600);
            if($end>$cursor){
                $start=max($originalStart,$cursor-120);
                [$sent,$duplicates,$ignored]=syncWindow($machine,$api,$credentials,$gateway,$identity,$start,$end,$ca);
                $persist($end);$cursor=$end;
                echo "Device connected. Recorded: $sent; duplicate: $duplicates; non-attendance/unsupported: $ignored.\n";
            }else echo "Device connected. Waiting for events.\n";
        } catch(Throwable $e){
            // Only our controlled operational messages; never provider bodies,
            // credentials, request payloads, URL tokens or stack traces.
            echo "Sync paused; cursor retained. ".($e instanceof RuntimeException?$e->getMessage():'Check configuration and device response.')."\n";
            if($once)exit(1);
        }
        if(!$once)sleep($delay);
    } while(!$once);
} catch(Throwable $e) {
    fwrite(STDERR,"Gateway configuration error. ".($e instanceof RuntimeException?$e->getMessage():'Check JSON and PHP configuration.')."\n");exit(1);
}
