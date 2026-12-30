<?php

namespace App\Attendance;

use App\Exceptions\ApiException;
use App\Models\AttendanceDevice;
use App\Security\TenantEntitlementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Carbon\CarbonImmutable;

/** A Laragon/local-only operation. A hosted server must never probe a tenant's LAN. */
final class LocalAttendanceSync
{
    public function __construct(private readonly AttendanceEventWriter $writer) {}

    public function available(Request $request): bool
    {
        return config('app.env') === 'local'
            && in_array($request->server('REMOTE_ADDR'), ['127.0.0.1','::1','::ffff:127.0.0.1'], true);
    }

    public function run(AttendanceDevice $device, Request $request, bool $sync): array
    {
        abort_unless($this->available($request), 403);
        $host = $device->host;
        $ip = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
        if (!$ip || !preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.)/', $host) || !in_array((int)$device->port, [80,443,8080,8443], true)) {
            throw new ApiException('ATTENDANCE_LOCAL_ADDRESS_REQUIRED','Local sync requires a private IPv4 LAN address and HTTP/HTTPS port (80,443,8080,8443).',422);
        }
        if (!$device->enabled || !$device->device_credentials) throw new ApiException('ATTENDANCE_CREDENTIALS_REQUIRED','Enable the device and save its machine username and password first.',422);
        $snapshot = [$device->host,(int)$device->port,$device->protocol,$device->device_credentials];
        $endpoint = $device->protocol.'://'.$host.':'.$device->port;
        $makeHttp = fn()=>Http::withDigestAuth($device->device_credentials['username'],$device->device_credentials['password'])
            ->connectTimeout(3)->timeout(5)->withoutRedirecting()->withOptions(['progress'=>static function ($total,$downloaded) {
                if ($total > 2097152 || $downloaded > 2097152) throw new \RuntimeException('Attendance response size exceeded.');
            }]);
        $stage = 'device connection';
        try {
            $response = $makeHttp()->get($endpoint.'/ISAPI/System/deviceInfo')->throw();
            $node = $response->json(); $node = $node['DeviceInfo'] ?? $node;
            if (!is_array($node)) {
                $raw = $response->body();
                $xml = stripos($raw,'<!DOCTYPE')===false ? @simplexml_load_string($raw,\SimpleXMLElement::class,LIBXML_NONET) : false;
                $node = $xml ? ['model'=>(string)$xml->model,'serialNumber'=>(string)$xml->serialNumber] : [];
            }
            $serial = $node['serialNumber'] ?? null; $model = $node['model'] ?? null;
            if (!is_string($serial)||!$serial||strlen($serial)>128||!is_string($model)||!$model||strlen($model)>128) throw new \RuntimeException('Invalid device identity.');
            if(($device->reported_serial && !hash_equals($device->reported_serial,$serial))||($device->cloud_serial && !hash_equals($device->cloud_serial,$serial))) throw new \RuntimeException('Device identity changed.');
            $events=[]; $end=null;
            if ($sync) {
                $stage = 'event setup';
                $cursor = $device->local_sync_cursor_at?->getTimestamp() ?? time()-3600;
                $end=min(time(),$cursor+3600); $start=$cursor-120; $offset=0; $complete=false; $search=bin2hex(random_bytes(12));
                require_once dirname(base_path()).'/tools/attendance-gateway/HikvisionEvent.php';
                for($i=0;$i<10;$i++){
                    $stage = 'event request';
                    $json=$makeHttp()->asJson()->post($endpoint.'/ISAPI/AccessControl/AcsEvent?format=json',['AcsEventCond'=>['searchID'=>$search,'searchResultPosition'=>$offset,'maxResults'=>30,'major'=>5,'minor'=>0,'startTime'=>gmdate('Y-m-d\\TH:i:s+00:00',$start),'endTime'=>gmdate('Y-m-d\\TH:i:s+00:00',$end)]])->throw()->json();
                    $stage = 'event response';
                    $data=$json['AcsEvent']??null; $state=$data['responseStatusStrg']??null; $records=$data['InfoList']??[];
                    if(!is_array($data)||!in_array($state,['OK','MORE','NO MATCH'],true)||!is_array($records)||!array_is_list($records)||($state==='NO MATCH'&&count($records)))throw new \RuntimeException('Invalid event page.');
                    $stage = 'event normalization';
                    foreach($records as $row){if(!is_array($row))throw new \RuntimeException('Invalid event record.');$event=blueposHikvisionEvent($row,$serial);if($event){if(isset($events[$event['event_key']])&&$events[$event['event_key']]!==$event)throw new \RuntimeException('Conflicting event.');$events[$event['event_key']]=$event;}}
                    $offset+=count($records);
                    if($state!=='MORE'){if(is_numeric($data['totalMatches']??null)&&$offset<(int)$data['totalMatches'])throw new \RuntimeException('Incomplete event page.');$complete=true;break;}
                    if(!$records)throw new \RuntimeException('Incomplete event page.');
                }
                if(!$complete)throw new \RuntimeException('Event batch exceeds safe limit; cursor retained.');
            }
        } catch (\Throwable $failure) {
            // Never expose machine error payloads, addresses in exception messages or credentials.
            throw new ApiException('ATTENDANCE_LOCAL_SYNC_FAILED','Machine '.$stage.' failed ('.class_basename($failure).'). Check device IP, port, credentials, ISAPI and clock. No sync cursor was advanced.',422);
        }
        return DB::transaction(function()use($device,$snapshot,$serial,$model,$sync,$events,$end){
            $row=AttendanceDevice::query()->where('tenant_id',$device->tenant_id)->where('branch_id',$device->branch_id)->whereKey($device->id)->lockForUpdate()->firstOrFail();
            if(!$row->enabled || !$row->tenant || !app(TenantEntitlementService::class)->hasFeature($row->tenant,'attendance_machine')||[$row->host,(int)$row->port,$row->protocol,$row->device_credentials]!==$snapshot||($row->reported_serial&&!hash_equals($row->reported_serial,$serial))||($row->cloud_serial&&!hash_equals($row->cloud_serial,$serial)))throw new ApiException('ATTENDANCE_DEVICE_CHANGED','Device settings changed. Retry the operation.',409);
            $row->reported_model=$model;$row->reported_serial=$serial;$row->connection_ok=true;$row->last_connected_at=now();$row->last_seen_at=now();
            $result=$sync?$this->writer->write($row,array_values($events)):['inserted'=>0,'duplicates'=>0,'unmapped'=>0];
            if($sync&&$end!==null&&(!$row->local_sync_cursor_at||$row->local_sync_cursor_at->getTimestamp()<$end))$row->local_sync_cursor_at=CarbonImmutable::createFromTimestampUTC($end);
            $row->save();return ['connection_ok'=>true,'serial'=>$serial,'model'=>$model]+$result;
        });
    }
}
