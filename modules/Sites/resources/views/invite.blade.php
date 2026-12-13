{{-- Dec 2026: the agent's "Invite to my home search" link. Signs this browser in as the person invited, then opens the search. --}}
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title>Opening your home search…</title>
<style>body{font-family:system-ui,-apple-system,'Segoe UI',sans-serif;display:grid;place-items:center;min-height:90vh;margin:0;color:#16181d;padding:24px;text-align:center}a{color:inherit}</style></head>
<body><main><p id="msg" role="status">Opening your home search…</p><p id="alt" hidden><a href="/homes">Search homes</a></p></main>
<script nonce="{{ Vite::cspNonce() }}">
(function(){var msg=document.getElementById('msg'),alt=document.getElementById('alt');
function get(k){try{return JSON.parse(localStorage.getItem(k)||'null');}catch(e){return null;}}
function set(k,v){try{localStorage.setItem(k,JSON.stringify(v));}catch(e){}}
var vid=get('ra_vid');if(!vid){var a=new Uint8Array(16);crypto.getRandomValues(a);vid=Array.prototype.map.call(a,function(b){return('0'+b.toString(16)).slice(-2);}).join('');set('ra_vid',vid);}
fetch('/_auth/invite',{method:'POST',headers:{'Content-Type':'application/json',Accept:'application/json'},body:JSON.stringify({token:@json($token),vid:vid})})
.then(function(r){return r.json().then(function(j){return{ok:r.ok,j:j};});}).then(function(x){
if(!x.ok){msg.textContent=x.j.message||'This link has expired.';alt.hidden=false;return;}
set('ra_me',{token:x.j.token,name:x.j.name,email:x.j.email,favourites:x.j.favourites});set('ra_known',1);location.replace(x.j.to);})
.catch(function(){msg.textContent='Something went wrong. Please try the link again.';alt.hidden=false;});})();
</script></body></html>
