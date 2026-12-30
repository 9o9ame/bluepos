import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { apiFetch } from '../api/client'
import { useAuth } from '../features/auth/AuthProvider'
import { useCan } from '../features/auth/useCan'
import { UiButton } from '../components/ui/UiButton'
import { UiModal } from '../components/ui/UiModal'
import { UiSelect } from '../components/ui/UiSelect'
import { UiSkeleton } from '../components/ui/UiSkeleton'
import { UiDatePicker } from '../components/ui/UiDatePicker'
import { PosDataGrid } from '../components/desktop/PosDataGrid'

type Mapping={employee_device_id:string;membership_ulid:string}
type Device={cloud_available:boolean;cloud_paired:boolean;cloud_serial:string|null;cloud_last_seen_at:string|null;cloud_last_result:string|null;ulid:string;name:string;model:string|null;host:string;port:number;protocol:'http'|'https';enabled:boolean;paired:boolean;connection_ok:boolean|null;last_seen_at:string|null;last_connected_at:string|null;last_event_at:string|null;reported_model:string|null;reported_serial:string|null;mappings:Mapping[]}
type Staff={ulid:string;name:string;username:string}
type AttendanceEvent={ulid:string;device_name:string;employee_name:string|null;employee_device_id:string;occurred_at:string;direction:'in'|'out'|'unknown';received_at:string}
type Pair={device_ulid:string;gateway_token:string;host:string;port:number;protocol:string}
type DeviceForm={name:string;model:string;host:string;port:string;protocol:'http'|'https';enabled:boolean}
const blank:DeviceForm={name:'',model:'',host:'',port:'80',protocol:'http',enabled:true}
const base='/api/attendance'
const localDate=()=>{const d=new Date();return new Date(d.getTime()-d.getTimezoneOffset()*60000).toISOString().slice(0,10)}
const when=(date:string|null,zone?:string)=>date?new Date(date).toLocaleString(undefined,zone?{timeZone:zone}:undefined):'—'
const connection=(row:Device)=>!row.enabled?'Disabled':!row.paired?'Not paired':!row.last_seen_at?'Awaiting gateway':Date.now()-Date.parse(row.last_seen_at)>600000?'Gateway offline':row.connection_ok?'Connection verified':'Connection not verified'

export function AttendanceMachinePage(){
  const {session}=useAuth()
  const canView=useCan('attendance.view')
  const canManage=useCan('attendance.manage')
  const entitled=session?.entitlements?.features.includes('attendance_machine')??false
  const allowed=entitled&&(canView||canManage)
  const scope=[session?.tenant.ulid,session?.branch.ulid]
  const client=useQueryClient()
  const [selected,setSelected]=useState('')
  const [editor,setEditor]=useState<'new'|Device|null>(null)
  const [form,setForm]=useState<DeviceForm>(blank)
  const [mapDevice,setMapDevice]=useState<Device|null>(null)
  const [mappings,setMappings]=useState<Mapping[]>([])
  const [staffSearch,setStaffSearch]=useState('')
  const [pair,setPair]=useState<Pair|null>(null)
  const [cloud,setCloud]=useState<Device|null>(null)
  const [cloudSerial,setCloudSerial]=useState('')
  const [cloudPath,setCloudPath]=useState('')
  const openCloud=(r:Device)=>{setCloud(r);setCloudSerial(r.reported_serial??r.cloud_serial??'');setCloudPath('');setError('')}
  const closeCloud=()=>{setCloud(null);setCloudPath('');setCloudSerial('')}
  const pairCloud=()=>{if(!cloud)return;void action(()=>apiFetch<{path:string}>(base+'/devices/'+cloud.ulid+'/cloud-pair',{method:'POST',body:JSON.stringify({serial:cloudSerial})}),r=>{setCloudPath(r.path);setCloud(old=>old?{...old,cloud_paired:true}:null)})}
  const revokeCloud=()=>{if(!cloud)return;void action(()=>apiFetch<Device>(base+'/devices/'+cloud.ulid+'/cloud-unpair',{method:'POST'}),()=>{setNotice('Cloud Push access revoked.');closeCloud()})}
  const [confirmDevice,setConfirmDevice]=useState<{device:Device;action:'pair'|'unpair'}|null>(null)
  const [from,setFrom]=useState(localDate)
  const [to,setTo]=useState(localDate)
  const [page,setPage]=useState(1)
  const [busy,setBusy]=useState(false)
  const [error,setError]=useState('')
  const [notice,setNotice]=useState('')
  const devices=useQuery({queryKey:[...scope,'attendance-devices'],queryFn:()=>apiFetch<{data:Device[]}>(base+'/devices'),enabled:allowed})
  const staff=useQuery({queryKey:[...scope,'attendance-staff',staffSearch],queryFn:()=>apiFetch<{data:Staff[]}>(base+'/employees?'+new URLSearchParams({q:staffSearch})),enabled:allowed&&!!mapDevice})
  const events=useQuery({queryKey:[...scope,'attendance-events',selected,from,to,page],queryFn:()=>apiFetch<{data:AttendanceEvent[];meta:{total:number;current_page:number;last_page:number;timezone:string}}>(base+'/events?'+new URLSearchParams({date_from:from,date_to:to,page:String(page),...(selected?{device_ulid:selected}:{})})),enabled:allowed&&!!from&&!!to&&from<=to})
  const refresh=()=>{void devices.refetch();void events.refetch()}
  const action=async<T,>(fn:()=>Promise<T>,success:(result:T)=>void)=>{
    setBusy(true);setError('');setNotice('')
    try{const result=await fn();success(result);await client.invalidateQueries({queryKey:[...scope,'attendance-devices']})}
    catch{setError('Action failed. Check your permission, selected branch and entered information.')}
    finally{setBusy(false)}
  }
  const edit=(row?:Device)=>{
    setError('');setEditor(row??'new');setForm(row?{name:row.name,model:row.model??'',host:row.host,port:String(row.port),protocol:row.protocol,enabled:row.enabled}:blank)
  }
  const save=()=>{if(!editor)return
    const path=base+'/devices'+(editor==='new'?'':'/'+editor.ulid)
    void action(()=>apiFetch<Device>(path,{method:editor==='new'?'POST':'PATCH',body:JSON.stringify({...form,port:Number(form.port)})}),()=>{setEditor(null);setNotice('Device configuration saved. Test connectivity through its local gateway.')})
  }
  const openMappings=(row:Device)=>{setError('');setMapDevice(row);setMappings(row.mappings.map(m=>({...m})));setStaffSearch('')}
  const saveMappings=()=>{if(!mapDevice)return
    if(mappings.some(m=>!m.employee_device_id.trim()||!m.membership_ulid)){setError('Select employee and enter their exact device ID.');return}
    void action(()=>apiFetch<Device>(base+'/devices/'+mapDevice.ulid+'/mappings',{method:'PUT',body:JSON.stringify({mappings})}),()=>{setMapDevice(null);setNotice('Employee ID mapping saved. Historical events are unchanged.')})
  }
  const runPair=()=>{if(!confirmDevice)return
    const {device,action:kind}=confirmDevice
    if(kind==='pair')void action(()=>apiFetch<Pair>(base+'/devices/'+device.ulid+'/pair',{method:'POST'}),result=>{setConfirmDevice(null);setPair(result)})
    else void action(()=>apiFetch<Device>(base+'/devices/'+device.ulid+'/unpair',{method:'POST'}),()=>{setConfirmDevice(null);setNotice('Gateway access revoked.')})
  }
  if(!allowed)return <p role="alert">Attendance Machine is not enabled for your tenant or role.</p>
  return <section className="space-y-3">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <h1 className="text-lg font-semibold">Attendance Machine</h1>
      <div className="flex gap-2"><UiButton variant="info" onClick={refresh}>Refresh</UiButton>{canManage&&<UiButton variant="primary" onClick={()=>edit()}>Add Device</UiButton>}</div>
    </div>
    <p className="text-[12px] text-[var(--ui-text-muted)]">Selected branch: {session?.branch.name}. Device connection is checked from the local gateway; no fingerprint or face template is uploaded.</p>
    {notice&&<p role="status" className="text-[12px]">{notice}</p>}
    {error&&<p role="alert" className="text-[12px] text-[var(--ui-danger)]">{error}</p>}
    <h2 className="text-[13px] font-semibold">Device Configuration</h2>
    {devices.isLoading&&<UiSkeleton label="Loading attendance devices…"/>}
    {devices.isError&&<p role="alert">Unable to load attendance devices.</p>}
    {devices.data&&<PosDataGrid rows={devices.data.data} rowKey={row=>row.ulid} columns={[
      {key:'name',header:'Device',render:r=><>{r.name}<br/><small>{r.reported_model??r.model??'Hikvision / ISAPI'}</small></>},
      {key:'host',header:'Connection',render:r=>r.protocol+'://'+r.host+':'+r.port},
      {key:'status',header:'Status',render:connection},
      {key:'mapping',header:'Mapped employees',render:r=>r.mappings.length},
      {key:'last',header:'Last sync',render:r=>when(r.last_seen_at)},
      {key:'cloud',header:'Cloud Push',render:r=>!r.cloud_available?'Disabled on server':!r.cloud_paired?'Not paired':r.cloud_last_seen_at?when(r.cloud_last_seen_at)+' · '+(r.cloud_last_result??''):'Awaiting event'},
      {key:'actions',header:'Actions',render:r=>canManage?<div className="flex flex-wrap gap-1">
        <UiButton variant="info" onClick={()=>edit(r)}>Configure</UiButton>
        <UiButton variant="info" onClick={()=>openMappings(r)}>Map Employees</UiButton>
        <UiButton variant="primary" onClick={()=>setConfirmDevice({device:r,action:'pair'})}>{r.paired?'Rotate Gateway':'Gateway Setup'}</UiButton>
        {r.paired&&<UiButton variant="warning" onClick={()=>setConfirmDevice({device:r,action:'unpair'})}>Revoke Gateway</UiButton>}
        {(r.cloud_available||r.cloud_paired)&&<UiButton variant="info" onClick={()=>openCloud(r)}>Cloud Push Setup</UiButton>}
      </div>:<UiButton onClick={()=>{setSelected(r.ulid);setPage(1)}}>View Events</UiButton>},
    ]}/>}
    <div className="flex flex-wrap items-end gap-2 text-[12px]">
      <h2 className="text-[13px] font-semibold">Attendance Events</h2>
      <label>Device <UiSelect value={selected} onChange={v=>{setSelected(v);setPage(1)}} options={[{value:'',label:'All branch devices'},...(devices.data?.data??[]).map(d=>({value:d.ulid,label:d.name}))]}/></label>
      <label>From <UiDatePicker type="date" value={from} onChange={e=>{setFrom(e.target.value);setPage(1)}}/></label>
      <label>To <UiDatePicker type="date" value={to} onChange={e=>{setTo(e.target.value);setPage(1)}}/></label>
    </div>
    {from>to&&<p role="alert">Select a valid date range.</p>}
    {events.isLoading&&<UiSkeleton label="Loading attendance logs…"/>}
    {events.isError&&<p role="alert">Unable to load attendance events.</p>}
    {events.data&&<>
      <PosDataGrid rows={events.data.data} rowKey={e=>e.ulid} columns={[
        {key:'time',header:'Device event time',render:e=>when(e.occurred_at,events.data?.meta.timezone)},
        {key:'employee',header:'Employee',render:e=>e.employee_name??'Unmapped employee'},
        {key:'id',header:'Device ID',render:e=>e.employee_device_id},
        {key:'device',header:'Machine',render:e=>e.device_name},
        {key:'direction',header:'Attendance',render:e=>e.direction==='in'?'IN':e.direction==='out'?'OUT':'Unknown'},
        {key:'received',header:'Received time',render:e=>when(e.received_at,events.data?.meta.timezone)},
      ]}/>
      <div className="flex items-center gap-2 text-[12px]">{events.data.meta.total} events · {events.data.meta.timezone}
        <UiButton disabled={page<=1} onClick={()=>setPage(v=>v-1)}>Previous</UiButton>
        <UiButton disabled={page>=events.data.meta.last_page} onClick={()=>setPage(v=>v+1)}>Next</UiButton>
      </div>
    </>}
    {editor&&<UiModal title={editor==='new'?'Add Attendance Device':'Configure Attendance Device'} onClose={()=>!busy&&setEditor(null)} size="md" footer={<><UiButton disabled={busy} onClick={()=>setEditor(null)}>Cancel</UiButton><UiButton variant="primary" disabled={busy||!form.name.trim()||!form.host.trim()||!Number(form.port)} onClick={save}>Save</UiButton></>}>
      <div className="space-y-2 text-[12px]">
        {(['name','model','host','port'] as const).map(key=><label className="block" key={key}>{key==='host'?'Machine LAN IP / hostname':key==='port'?'Port':key==='model'?'Model (optional)':'Device name'}
          <input className="desktop-input w-full" value={form[key]} onChange={e=>setForm(old=>({...old,[key]:e.target.value}))}/>
        </label>)}
        <label className="block">Protocol <UiSelect searchable={false} value={form.protocol} options={[{value:'http',label:'HTTP (local LAN)'},{value:'https',label:'HTTPS'}]} onChange={v=>setForm(old=>({...old,protocol:v as DeviceForm['protocol']}))}/></label>
        <label className="flex gap-2"><input type="checkbox" checked={form.enabled} onChange={e=>setForm(old=>({...old,enabled:e.target.checked}))}/> Enabled</label>
        <p>Machine username/password are configured locally on the gateway PC, never transmitted to BluePOS. Changing the network address requires pairing again.</p>
        {error&&<p role="alert" className="text-[var(--ui-danger)]">{error}</p>}
      </div>
    </UiModal>}
    {mapDevice&&<UiModal title={'Employee ID Mapping — '+mapDevice.name} size="lg" onClose={()=>!busy&&setMapDevice(null)} footer={<><UiButton disabled={busy} onClick={()=>setMapDevice(null)}>Cancel</UiButton><UiButton variant="primary" disabled={busy} onClick={saveMappings}>Save Mapping</UiButton></>}>
      <div className="space-y-2 text-[12px]">
        <label>Search eligible employees <input className="desktop-input" value={staffSearch} onChange={e=>setStaffSearch(e.target.value)}/></label>
        <UiButton variant="info" onClick={()=>setMappings(old=>[...old,{employee_device_id:'',membership_ulid:''}])}>Add Mapping</UiButton>
        {mappings.map((m,i)=><div key={i} className="flex items-end gap-2">
          <label>Device ID <input className="desktop-input" value={m.employee_device_id} onChange={e=>setMappings(old=>old.map((r,j)=>j===i?{...r,employee_device_id:e.target.value}:r))}/></label>
          <label className="flex-1">Employee <UiSelect value={m.membership_ulid} searchable options={[{value:'',label:'Select employee'},...(staff.data?.data??[]).map(p=>({value:p.ulid,label:p.name+' ('+p.username+')'})),...(m.membership_ulid&&!(staff.data?.data??[]).some(p=>p.ulid===m.membership_ulid)?[{value:m.membership_ulid,label:'Existing selection'}]:[])]}
            onChange={v=>setMappings(old=>old.map((r,j)=>j===i?{...r,membership_ulid:v}:r))}/></label>
          <UiButton variant="danger" onClick={()=>setMappings(old=>old.filter((_,j)=>i!==j))}>Remove</UiButton>
        </div>)}
        <p>One active employee per device ID. Existing attendance events keep their original mapping.</p>
        {error&&<p role="alert" className="text-[var(--ui-danger)]">{error}</p>}
      </div>
    </UiModal>}
    {confirmDevice&&<UiModal title={confirmDevice.action==='pair'?'Pair Local Gateway':'Revoke Local Gateway'} onClose={()=>!busy&&setConfirmDevice(null)} footer={<><UiButton disabled={busy} onClick={()=>setConfirmDevice(null)}>Cancel</UiButton><UiButton variant="warning" disabled={busy} onClick={runPair}>Confirm</UiButton></>}>
      <p>{confirmDevice.action==='pair'?'A new one-time gateway token will be generated. Any old gateway token stops working.':'The current gateway token will stop working immediately. Existing events are preserved.'}</p>
    </UiModal>}
    {cloud&&<UiModal title="Hikvision Cloud Push Setup" size="lg" onClose={()=>!busy&&closeCloud()} footer={<>
      <UiButton disabled={busy} onClick={closeCloud}>Close</UiButton>
      {cloud.cloud_paired&&<UiButton variant="warning" disabled={busy} onClick={revokeCloud}>Revoke Cloud Push</UiButton>}
      {!cloudPath&&<UiButton variant="primary" disabled={busy||!cloudSerial.trim()||!cloud.cloud_available||window.location.protocol!=='https:'} onClick={pairCloud}>{cloud.cloud_paired?'Rotate Secret URL':'Generate Secret URL'}</UiButton>}
      {cloudPath&&<UiButton variant="info" feedback="copy" onAction={async()=>{await navigator.clipboard.writeText(cloudPath);return true}}>Copy Path</UiButton>}
    </>}>
      <div className="space-y-2 text-[12px]">
        <label className="block">Machine serial number (exact actual serial)<input className="desktop-input w-full" value={cloudSerial} onChange={e=>setCloudSerial(e.target.value)} disabled={!!cloudPath}/></label>
        <p>HTTPS and server access/error log redaction are required. Generation/rotation authorizes this machine immediately; old URL stops working. Never share the path or screenshot it.</p>
        {cloudPath&&<><p>HTTP Listening → Domain: {window.location.hostname} · Port: {window.location.port||443} · Protocol: HTTPS. Paste exact URL / path:</p><pre className="break-all whitespace-pre-wrap">{cloudPath}</pre><p>Shown once. Configure the actual device, perform a mapped test scan, and refresh to check the Cloud Push status and events. JSON event_log only; physical device compatibility is not yet verified.</p></>}
        {error&&<p role="alert">{error}</p>}
      </div>
    </UiModal>}
    {pair&&<UiModal title="Gateway Setup — copy once" size="lg" onClose={()=>setPair(null)} footer={<><UiButton onClick={()=>setPair(null)}>Close</UiButton><UiButton variant="info" feedback="copy" onAction={async()=>{await navigator.clipboard.writeText(JSON.stringify({server_url:window.location.origin,device_ulid:pair.device_ulid,gateway_token:pair.gateway_token,host:pair.host,port:pair.port,protocol:pair.protocol,username:'',password:''},null,2));return true}}>Copy Configuration</UiButton></>}>
      <p>Only copy this configuration to the authorized PC on the machine's LAN. The token is shown once. Add the local machine credentials to the private configuration file.</p>
      <pre className="whitespace-pre-wrap break-all text-[12px]">{JSON.stringify({server_url:window.location.origin,device_ulid:pair.device_ulid,gateway_token:pair.gateway_token,host:pair.host,port:pair.port,protocol:pair.protocol,username:'',password:''},null,2)}</pre>
    </UiModal>}
  </section>
}
