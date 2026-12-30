<?php

namespace App\Attendance;

/** Fixed ISAPI paths, an already-validated literal private-LAN endpoint,
 * verified TLS, no proxies/redirects, and bounded response bodies/time.
 * This is the same Digest transport used by the independently tested gateway.
 */
class LocalHikvisionClient
{
    public function read(string $endpoint, array $credentials, string $path, ?array $body = null): array
    {
        if (!in_array($path,['/ISAPI/System/deviceInfo','/ISAPI/AccessControl/AcsEvent?format=json'],true)) {
            throw new \RuntimeException('Unsupported ISAPI path.');
        }
        if (!extension_loaded('curl')) {
            throw new \RuntimeException('cURL extension unavailable.');
        }
        $ch=curl_init($endpoint.$path);
        $raw='';
        $headers=['Accept: application/json, application/xml'];
        $options=[
            CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>5,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,
            CURLOPT_PROXY=>'',CURLOPT_HTTPAUTH=>CURLAUTH_DIGEST,CURLOPT_USERNAME=>$credentials['username'],CURLOPT_PASSWORD=>$credentials['password'],
            CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$raw):int{
                if(strlen($raw)+strlen($chunk)>2097152)return 0;
                $raw.=$chunk;return strlen($chunk);
            },
        ];
        if($body!==null){
            $options[CURLOPT_POST]=true;$options[CURLOPT_POSTFIELDS]=json_encode($body,JSON_THROW_ON_ERROR);$headers[]='Content-Type: application/json';
        }
        $options[CURLOPT_HTTPHEADER]=$headers;
        try{
            curl_setopt_array($ch,$options);
            $ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
            if($ok===false||$status<200||$status>=300)throw new \RuntimeException('Device HTTP request failed.');
            return ['raw'=>$raw,'json'=>json_decode($raw,true)];
        }finally{curl_close($ch);}
    }
}
