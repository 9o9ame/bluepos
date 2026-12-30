import { useEffect, useRef, useState } from 'react'
import { UiModal } from '../ui/UiModal'
import { UiButton } from '../ui/UiButton'

type Recaptcha={render:(node:HTMLElement,params:{sitekey:string;callback:(token:string)=>void;'expired-callback':()=>void;'error-callback':()=>void})=>number;reset:(widget:number)=>void}
let loading:Promise<Recaptcha>|null=null
function load():Promise<Recaptcha>{
  const get=()=> (window as Window&{grecaptcha?:Recaptcha}).grecaptcha
  if(get()?.render)return Promise.resolve(get()!)
  if(loading)return loading
  loading=new Promise((resolve,reject)=>{
    const script=document.createElement('script')
    script.src='https://www.google.com/recaptcha/api.js?render=explicit'
    script.async=true;script.defer=true
    script.onload=()=>{
      let tries=0
      const timer=window.setInterval(()=>{
        const api=get()
        if(api?.render){window.clearInterval(timer);resolve(api)}
        else if(++tries>100){window.clearInterval(timer);loading=null;reject(new Error('reCAPTCHA not available'))}
      },100)
    }
    script.onerror=()=>{loading=null;script.remove();reject(new Error('Unable to load reCAPTCHA'))}
    document.head.appendChild(script)
  })
  return loading
}

export function PlatformCaptchaVerification({siteKey,onSubmit,onClose,busy}:{siteKey:string;onSubmit:(response:string)=>void;onClose:()=>void;busy:boolean}){
  const holder=useRef<HTMLDivElement>(null)
  const [token,setToken]=useState('')
  const [error,setError]=useState('')
  useEffect(()=>{
    const el=document.createElement('div');holder.current?.appendChild(el)
    let cancelled=false,widget:number|undefined,api:Recaptcha|undefined
    void load().then(value=>{
      if(cancelled)return
      api=value;widget=value.render(el,{sitekey:siteKey,callback:setToken,'expired-callback':()=>setToken(''),'error-callback':()=>{setToken('');setError('Challenge failed. Close and retry.') }})
    }).catch(()=>{if(!cancelled)setError('Could not load the reCAPTCHA challenge. Check your site key and network.')})
    return()=>{cancelled=true;if(api&&widget!==undefined)try{api.reset(widget)}catch{};el.remove()}
  },[siteKey])
  return <UiModal title="Verify Google reCAPTCHA" onClose={onClose} size="md" footer={<><UiButton disabled={busy} onClick={onClose}>Cancel</UiButton><UiButton variant="primary" disabled={!token||busy} onClick={()=>onSubmit(token)}>Verify Response</UiButton></>}>
    <p className="text-[12px]">Complete the provider challenge manually. The site key must allow this browser hostname. No secret key is sent to the browser.</p>
    <div ref={holder}/>
    {error&&<p role="alert" className="text-[var(--ui-danger)]">{error}</p>}
  </UiModal>
}
