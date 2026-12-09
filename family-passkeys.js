(() => {
  const panel = document.querySelector('[data-passkey]');
  if (!panel) return;
  const button = panel.querySelector('[data-mode]');
  const status = panel.querySelector('[role=status]');
  if (!window.PublicKeyCredential || !navigator.credentials || !window.isSecureContext) {
    status.textContent = 'Deze browser ondersteunt geen passkeys.';
    return;
  }
  const decode = s => Uint8Array.from(atob(s.replace(/-/g, '+').replace(/_/g, '/')), c => c.charCodeAt(0));
  const encode = bytes => btoa(Array.from(new Uint8Array(bytes), x => String.fromCharCode(x)).join(''))
    .replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  async function post(action, fields = {}) {
    const response = await fetch('?page=login', {method: 'POST',
      body: new URLSearchParams({action, csrf: panel.dataset.csrf, ...fields})});
    const result = await response.json();
    if (!response.ok || result.error) throw new Error(result.error || 'Probeer het opnieuw.');
    return result;
  }
  button.hidden = false;
  button.addEventListener('click', async () => {
    button.disabled = true;
    const creating = button.dataset.mode === 'create';
    try {
      const current = panel.querySelector('[data-current]');
      const {publicKey} = await post(creating ? 'pk_create' : 'pk_get', current ? {current: current.value} : {});
      if (current) current.value = '';
      publicKey.challenge = decode(publicKey.challenge);
      if (creating) {
        publicKey.user.id = decode(publicKey.user.id);
        for (const key of publicKey.excludeCredentials || []) key.id = decode(key.id);
      }
      const credential = creating ? await navigator.credentials.create({publicKey}) : await navigator.credentials.get({publicKey});
      const r = credential.response;
      const fields = creating ? {attestation: encode(r.attestationObject)} :
        {auth: encode(r.authenticatorData), signature: encode(r.signature), handle: encode(r.userHandle),
         remember: document.querySelector('[name=remember]')?.checked ? '1' : ''};
      const {page, news} = await post('pk_finish', {...fields, id: encode(credential.rawId), client: encode(r.clientDataJSON)});
      location.assign(news > 0 ? '?page=news&bericht=' + encodeURIComponent(news) : '?page=' + encodeURIComponent(page));
    } catch (error) {
      status.textContent = error.name === 'NotAllowedError' ? 'De aanvraag is geannuleerd of verlopen.' :
        error.name === 'InvalidStateError' ? 'Dit toestel heeft al een passkey voor dit account.' : error.message;
    } finally { button.disabled = false; }
  });
})();
