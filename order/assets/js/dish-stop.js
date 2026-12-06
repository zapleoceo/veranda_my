'use strict';
const form=document.getElementById('hold');
const post=async(url,body)=>{
    const response=await fetch(url,{method:'POST',credentials:'same-origin',headers:{'X-Csrf-Token':form.dataset.token,Accept:'application/json'},body});
    let result={};try{result=await response.json();}catch{}
    if(!response.ok||!result.ok) throw new Error(result.error||'Не сохранено. Проверьте вход и попробуйте ещё раз.');
};
const reload=()=>{location.replace('/delivery-manager/#log');location.reload();};
form?.addEventListener('submit',async(event)=>{
    event.preventDefault();
    const button=form.querySelector('button'), status=document.getElementById('status');
    button.disabled=true;status.textContent=form.scope.value==='not_cooking'?'Скрываю в кассе Poster…':'Сохраняю…';
    try { await post(form.action,new URLSearchParams(new FormData(form))); reload(); }
    catch(error){status.textContent=error.message||'Не сохранено';button.disabled=false;}
});
document.addEventListener('click',async(event)=>{
    const button=event.target.closest('button[data-end]');
    if(!button||!form) return;
    button.disabled=true;button.textContent='Снимаю…';
    try { await post(button.dataset.end,new URLSearchParams()); reload(); }
    catch(error){button.textContent=error.message||'Не снято';button.disabled=false;}
});
