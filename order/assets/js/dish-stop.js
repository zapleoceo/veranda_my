'use strict';
const form=document.getElementById('hold');
form?.addEventListener('submit',async(event)=>{
    event.preventDefault();
    const button=form.querySelector('button'), status=document.getElementById('status');
    button.disabled=true;status.textContent='Сохраняю…';
    try {
        const response=await fetch(form.action,{method:'POST',credentials:'same-origin',headers:{'X-Csrf-Token':form.dataset.token,Accept:'application/json'},body:new URLSearchParams(new FormData(form))});
        const result=await response.json();
        if(!response.ok||!result.ok) throw new Error(result.error||'Не сохранено. Проверьте вход и попробуйте ещё раз.');
        location.replace('/delivery-manager/#log');location.reload();
    } catch(error){status.textContent=error.message||'Не сохранено';button.disabled=false;}
});
