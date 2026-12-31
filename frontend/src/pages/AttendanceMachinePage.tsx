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

type Mapping={employee_device_id:string;membership_ulid:string;employee_name?:string|null}
type Device={credentials_configured:boolean;local_sync_available:boolean;connection_type:'local'|'cloud';cloud_available:boolean;cloud_paired:boolean;cloud_serial:string|null;cloud_last_seen_at:string|null;cloud_last_result:string|null;ulid:string;name:string;model:string|null;host:string;port:number;protocol:'http'|'https';enabled:boolean;paired:boolean;connection_ok:boolean|null;last_seen_at:string|null;last_connected_at:string|null;last_event_at:string|null;reported_model:string|null;reported_serial:string|null;mappings:Mapping[]}
type Staff={ulid:string;name:string;username:string}
type AttendanceEvent={ulid:string;device_name:string;employee_name:string|null;employee_device_id:string;occurred_at:string;direction:'in'|'out'|'unknown';received_at:string}
type Pair={device_ulid:string;gateway_token:string;host:string;port:number;protocol:string}
type DeviceForm={name:string;model:string;host:string;port:string;protocol:'http'|'https';enabled:boolean;connection_type:'local'|'cloud';username:string;password:string}
const blank:DeviceForm={name:'',model:'',host:'',port:'80',protocol:'http',enabled:true,connection_type:'local',username:'',password:''}
const base='/api/attendance'
const localDate=()=>{const d=new Date();return new Date(d.getTime()-d.getTimezoneOffset()*60000).toISOString().slice(0,10)}
const when=(date:string|null,zone?:string)=>date?new Date(date).toLocaleString(undefined,zone?{timeZone:zone}:undefined):'—'
const connection=(row:Device)=>!row.enabled?'Disabled':row.connection_ok?'Connection verified':row.paired?'Awaiting gateway':'Connection not verified'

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
    catch(e){setError(e instanceof Error?e.message:'Action failed. Check your permission, selected branch and entered information.')}
    finally{setBusy(false)}
  }
  const edit=(row?:Device)=>{
    setError('');setEditor(row??'new');setForm(row?{name:row.name,model:row.model??'',host:row.host,port:String(row.port),protocol:row.protocol,enabled:row.enabled,connection_type:row.connection_type??'local',username:'',password:''}:blank)
  }
  const save=()=>{if(!editor)return
    const path=base+'/devices'+(editor==='new'?'':'/'+editor.ulid)
    void action(()=>apiFetch<Device>(path,{method:editor==='new'?'POST':'PATCH',body:JSON.stringify({...form,port:Number(form.port)})}),()=>{setForm(blank);setEditor(null);setNotice('Device configuration saved. Use Test Connection or Cloud Push Setup.')})
  }
  const openMappings=(row:Device)=>{setError('');setMapDevice(row);setMappings(row.mappings.map(m=>({...m})));setStaffSearch('')}
  const saveMappings=()=>{if(!mapDevice)return
    if(mappings.some(m=>!m.employee_device_id.trim()||!m.membership_ulid)){setError('Select employee and enter their exact device ID.');return}
    void action(()=>apiFetch<Device>(base+'/devices/'+mapDevice.ulid+'/mappings',{method:'PUT',body:JSON.stringify({mappings:mappings.map(({employee_device_id,membership_ulid})=>({employee_device_id,membership_ulid}))})}),()=>{setMapDevice(null);setNotice('Employee ID mapping saved. Historical events are unchanged.')})
  }
  const runPair=()=>{if(!confirmDevice)return
    const {device,action:kind}=confirmDevice
    if(kind==='pair')void action(()=>apiFetch<Pair>(base+'/devices/'+device.ulid+'/pair',{method:'POST'}),result=>{setConfirmDevice(null);setPair(result)})
    else void action(()=>apiFetch<Device>(base+'/devices/'+device.ulid+'/unpair',{method:'POST'}),()=>{setConfirmDevice(null);setNotice('Gateway access revoked.')})
  }
  const test=(row:Device,sync=false)=>void action(()=>apiFetch<{connection_ok:boolean;inserted:number;duplicates:number;unmapped:number;serial:string;model:string}>(base+'/devices/'+row.ulid+(sync?'/sync-local':'/test-connection'),{method:'POST'}),result=>{setNotice(sync?'Attendance synchronized: '+result.inserted+' new, '+result.duplicates+' duplicates, '+result.unmapped+' unmapped.':'Connection verified: '+result.model);void events.refetch()})
  const downloadGateway=()=>{
    if(!pair)return
    const cfg={server_url:window.location.origin,device_ulid:pair.device_ulid,gateway_token:pair.gateway_token,managed_configuration:true}
    const url=URL.createObjectURL(new Blob([JSON.stringify(cfg,null,2)],{type:'application/json'}))
    const a=document.createElement('a');a.href=url;a.download='bluepos-attendance-'+pair.device_ulid+'.json';a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);setPair(null)
  }
  const selectedDevice=devices.data?.data.find(r=>r.ulid===selected)??devices.data?.data[0]
  if(!allowed)return <p role="alert">Attendance Machine is not enabled for your tenant or role.</p>
  return <section className="space-y-3">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <h1 className="text-lg font-semibold">Attendance Machine</h1>
      <div className="flex flex-wrap gap-2 items-center">
        {selectedDevice&&<UiSelect value={selectedDevice.ulid} onChange={v=>{setSelected(v);setPage(1)}} options={(devices.data?.data??[]).map(d=>({value:d.ulid,label:d.name}))}/>}
        <UiButton variant="info" onClick={refresh}>Refresh</UiButton>
        {canManage&&selectedDevice&&<>
          <UiButton variant="info" onClick={()=>openCloud(selectedDevice)}>Cloud Push Setup</UiButton>
          <UiButton variant="success" onClick={()=>openMappings(selectedDevice)}>Map Employee</UiButton>
          {selectedDevice.local_sync_available?<><UiButton variant="info" disabled={busy||!selectedDevice.credentials_configured} onClick={()=>test(selectedDevice)}>Test Connection</UiButton><UiButton variant="primary" disabled={busy||!selectedDevice.credentials_configured} onClick={()=>test(selectedDevice,true)}>Local Attendance Sync</UiButton></>:<UiButton variant="info" disabled={!selectedDevice.credentials_configured} onClick={()=>setConfirmDevice({device:selectedDevice,action:'pair'})}>Gateway Setup</UiButton>}
        </>}
        {canManage&&<UiButton variant="primary" onClick={()=>edit()}>Add Device</UiButton>}
      </div>
    </div>
    <p className="text-[12px] text-[var(--ui-text-muted)]">Selected branch: {session?.branch.name}. Configure machines, verify connectivity, map employees and receive attendance. No fingerprint or face template is uploaded.</p>
    {canManage&&<div className="rounded border border-[var(--ui-border)] bg-[var(--ui-surface)] p-3 text-[12px]">
      <h2 className="font-semibold">Quick setup</h2>
      <ol className="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4">
        <li><strong>1. Add Device</strong><br/>Enter the machine name, LAN address and credentials. Choose local network or cloud push.</li>
        <li><strong>2. Connect</strong><br/>Test Connection locally, or open Cloud Push Setup on a properly configured HTTPS host.</li>
        <li><strong>3. Map Employee</strong><br/>Match each machine employee ID to an existing BluePOS employee.</li>
        <li><strong>4. Verify attendance</strong><br/>Scan on the machine. Use Local Attendance Sync or refresh cloud events, then verify the actual employee and time.</li>
      </ol>
      {!selectedDevice&&<UiButton className="mt-2" variant="primary" onClick={()=>edit()}>Add first device</UiButton>}
    </div>}
    {notice&&<p role="status" className="text-[12px]">{notice}</p>}
    {error&&<p role="alert" className="text-[12px] text-[var(--ui-danger)]">{error}</p>}
    <h2 className="text-[13px] font-semibold">Device Configuration</h2>
    {devices.isLoading&&<UiSkeleton label="Loading attendance devices…"/>}
    {devices.isError&&<p role="alert">Unable to load attendance devices.</p>}
    {devices.data&&<PosDataGrid rows={devices.data.data} rowKey={row=>row.ulid} columns={[
      {key:'name',header:'Device',render:r=><>{r.name}<br/><small>{r.reported_model??r.model??'Hikvision / ISAPI'}</small></>},
      {key:'host',header:'Connection',render:r=><>{r.connection_type==='cloud'?'Cloud push':'Local network'}<br/><small>{r.protocol+'://'+r.host+':'+r.port}</small></>},
      {key:'status',header:'Status',render:connection},
      {key:'mapping',header:'Mapped employees',render:r=>r.mappings.length},
      {key:'last',header:'Last sync',render:r=>when(r.last_seen_at)},
      {key:'cloud',header:'Cloud Push',render:r=>!r.cloud_available?'Disabled on server':!r.cloud_paired?'Not paired':r.cloud_last_seen_at?when(r.cloud_last_seen_at)+' · '+(r.cloud_last_result??''):'Awaiting event'},
      {key:'actions',header:'Actions',render:r=><div className="flex flex-wrap gap-1">
        <UiButton variant="info" onClick={()=>{setSelected(r.ulid);setPage(1)}}>Select</UiButton>
        {canManage&&<UiButton variant="info" onClick={()=>edit(r)}>Configure</UiButton>}
        {canManage&&r.paired&&<UiButton variant="warning" onClick={()=>setConfirmDevice({device:r,action:'unpair'})}>Revoke Gateway</UiButton>}</div>},
    ]}/>}
    {selectedDevice&&<section className="space-y-2">
      <h2 className="text-[13px] font-semibold">Employee ID Mapping — {selectedDevice.name}</h2>
      <PosDataGrid rows={selectedDevice.mappings} rowKey={m=>m.employee_device_id} columns={[
        {key:'employee',header:'Employee',render:m=>m.employee_name??'Unavailable employee'},
        {key:'id',header:'Device ID',render:m=>m.employee_device_id},
        {key:'action',header:'Action',render:()=>canManage?<UiButton variant="info" onClick={()=>openMappings(selectedDevice)}>Edit Mapping</UiButton>:null},
      ]}/>
    </section>}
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
      <div className="flex flex-wrap items-center gap-2 text-[12px]">{events.data.meta.total} events · {events.data.meta.timezone}
        <UiButton disabled={page<=1} onClick={()=>setPage(v=>v-1)}>Previous</UiButton>
        <UiButton disabled={page>=events.data.meta.last_page} onClick={()=>setPage(v=>v+1)}>Next</UiButton>
      </div>
    </>}
    {editor&&<UiModal title={editor==='new'?'Add Attendance Device':'Configure Attendance Device'} onClose={()=>{if(!busy){setEditor(null);setForm(blank)}}} size="lg" footer={<><UiButton disabled={busy} onClick={()=>{setEditor(null);setForm(blank)}}>Cancel</UiButton><UiButton variant="primary" disabled={busy||!form.name.trim()||!form.host.trim()||!Number(form.port)} onClick={save}>Save Device</UiButton></>}>
      <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-[12px]">
        <label className="block">Device Name *<input className="desktop-input w-full" value={form.name} onChange={e=>setForm(old=>({...old,name:e.target.value}))}/></label>
        <label className="block">Vendor<input className="desktop-input w-full" value="Hikvision" readOnly/></label>
        <label className="block">Model<input className="desktop-input w-full" value={form.model} onChange={e=>setForm(old=>({...old,model:e.target.value}))}/></label>
        <label className="block">Connection Type<UiSelect searchable={false} value={form.connection_type} options={[{value:'local',label:'Local network'},{value:'cloud',label:'Cloud push'}]} onChange={v=>setForm(old=>({...old,connection_type:v as DeviceForm['connection_type']}))}/></label>
        <label className="block sm:col-span-2">IP Address / Hostname *<input className="desktop-input w-full" value={form.host} onChange={e=>setForm(old=>({...old,host:e.target.value}))}/></label>
        <label className="block">Port *<input className="desktop-input w-full" inputMode="numeric" value={form.port} onChange={e=>setForm(old=>({...old,port:e.target.value}))}/></label>
        <label className="block">Protocol / API Version<UiSelect searchable={false} value={form.protocol} options={[{value:'http',label:'ISAPI / HTTP (LAN)'},{value:'https',label:'ISAPI / HTTPS'}]} onChange={v=>setForm(old=>({...old,protocol:v as DeviceForm['protocol']}))}/></label>
        <label className="block">Machine Username<input className="desktop-input w-full" autoComplete="off" placeholder={editor!=='new'&&editor.credentials_configured?'Saved — leave blank to retain':'admin'} value={form.username} onChange={e=>setForm(old=>({...old,username:e.target.value}))}/></label>
        <label className="block">Password / Secret<input className="desktop-input w-full" type="password" autoComplete="new-password" placeholder={editor!=='new'&&editor.credentials_configured?'Saved — leave blank to retain':'Required for local sync'} value={form.password} onChange={e=>setForm(old=>({...old,password:e.target.value}))}/></label>
        <label className="flex gap-2"><input type="checkbox" checked={form.enabled} onChange={e=>setForm(old=>({...old,enabled:e.target.checked}))}/> Enabled</label>
        <p className="sm:col-span-2">Machine credentials are encrypted and never displayed after saving. Local Desktop installation can test and sync directly. Hosted tenants use Cloud Push or a LAN gateway.</p>
        {error&&<p className="sm:col-span-2" role="alert">{error}</p>}
      </div>
    </UiModal>}
    {mapDevice&&<UiModal title={'Employee ID Mapping — '+mapDevice.name} size="lg" onClose={()=>!busy&&setMapDevice(null)} footer={<><UiButton disabled={busy} onClick={()=>setMapDevice(null)}>Cancel</UiButton><UiButton variant="primary" disabled={busy} onClick={saveMappings}>Save Mapping</UiButton></>}>
      <div className="space-y-2 text-[12px]">
        <label>Search eligible employees <input className="desktop-input" value={staffSearch} onChange={e=>setStaffSearch(e.target.value)}/></label>
        <UiButton variant="info" onClick={()=>setMappings(old=>[...old,{employee_device_id:'',membership_ulid:''}])}>Add Mapping</UiButton>
        {mappings.map((m,i)=><div key={i} className="flex flex-wrap items-end gap-2">
          <label>Device ID <input className="desktop-input" value={m.employee_device_id} onChange={e=>setMappings(old=>old.map((r,j)=>j===i?{...r,employee_device_id:e.target.value}:r))}/></label>
          <label className="flex-1 min-w-0 basis-40">Employee <UiSelect value={m.membership_ulid} searchable options={[{value:'',label:'Select employee'},...(staff.data?.data??[]).map(p=>({value:p.ulid,label:p.name+' ('+p.username+')'})),...(m.membership_ulid&&!(staff.data?.data??[]).some(p=>p.ulid===m.membership_ulid)?[{value:m.membership_ulid,label:'Existing selection'}]:[])]}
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
    {pair&&<UiModal title="Download Local Gateway Setup" size="md" onClose={()=>setPair(null)} footer={<><UiButton onClick={()=>setPair(null)}>Close</UiButton><UiButton variant="primary" onClick={downloadGateway}>Download Configuration</UiButton></>}>
      <p className="text-[12px]">Download the private configuration on the PC connected to the attendance machine. The paired gateway reads the encrypted machine settings securely from BluePOS. No username or password needs to be entered in a terminal. Keep the downloaded pairing file private.</p>
      <p className="text-[12px]">For an existing local BluePOS installation, use Test Connection and Local Attendance Sync directly instead.</p>
    </UiModal>}

  </section>
}
