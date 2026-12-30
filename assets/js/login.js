// Anmeldung mit Passkey (WebAuthn). Läuft auf der Anmeldeseite ohne die übrige App.
const box = document.getElementById('passkey-login');
const btn = document.getElementById('passkey-btn');
const msg = document.getElementById('passkey-msg');
const EN = document.documentElement.lang === 'en';

const b64u = (buf) => btoa(String.fromCharCode(...new Uint8Array(buf))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
const fromB64u = (s) => Uint8Array.from(atob(s.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((s.length + 3) % 4)), (c) => c.charCodeAt(0));

async function call(path, body) {
  const r = await fetch(btn.dataset.base + path, {
    method: 'POST', credentials: 'same-origin',
    headers: { 'content-type': 'application/json', accept: 'application/json', 'x-csrf-token': btn.dataset.csrf },
    body: JSON.stringify(body || {}),
  });
  const data = await r.json().catch(() => ({}));
  if (!r.ok) throw new Error(data.error || (EN ? 'Sign-in failed.' : 'Anmeldung fehlgeschlagen.'));
  return data;
}

async function signIn() {
  msg.textContent = '';
  btn.disabled = true;
  try {
    const o = await call('/login/passkey/options');
    const cred = await navigator.credentials.get({ publicKey: {
      challenge: fromB64u(o.challenge), rpId: o.rpId, timeout: o.timeout, userVerification: o.userVerification, allowCredentials: [],
    } });
    const r = cred.response;
    const res = await call('/login/passkey', {
      id: cred.id,
      clientDataJSON: b64u(r.clientDataJSON),
      authenticatorData: b64u(r.authenticatorData),
      signature: b64u(r.signature),
      userHandle: r.userHandle ? b64u(r.userHandle) : '',
    });
    location.href = res.redirect || btn.dataset.base + '/';
  } catch (e) {
    msg.textContent = e && e.name === 'NotAllowedError' ? (EN ? 'Cancelled, or no matching passkey found.' : 'Abgebrochen oder kein passender Passkey gefunden.') : (e.message || String(e));
  } finally {
    btn.disabled = false;
  }
}

if (box && window.PublicKeyCredential && window.isSecureContext) {
  box.hidden = false;
  btn.addEventListener('click', signIn);
}

// Passwort anzeigen, Hinweis auf Feststelltaste, Ladezustand beim Absenden
const pw = document.getElementById('login-password');
const toggle = document.getElementById('pw-toggle');
const caps = document.getElementById('caps-hint');
const form = document.getElementById('login-form');
const submit = document.getElementById('login-submit');
if (pw && toggle) {
  toggle.hidden = false;
  toggle.addEventListener('click', () => {
    const show = pw.type === 'password';
    pw.type = show ? 'text' : 'password';
    toggle.setAttribute('aria-pressed', show ? 'true' : 'false');
    toggle.setAttribute('aria-label', show ? toggle.dataset.hide : toggle.dataset.show);
    toggle.title = toggle.getAttribute('aria-label');
    pw.focus();
  });
  const capsCheck = (e) => { if (caps && e.getModifierState) caps.hidden = !e.getModifierState('CapsLock'); };
  pw.addEventListener('keydown', capsCheck);
  pw.addEventListener('keyup', capsCheck);
  pw.addEventListener('blur', () => { if (caps) caps.hidden = true; });
}
if (form && submit) {
  form.addEventListener('submit', () => {
    if (pw && pw.type === 'text') pw.type = 'password';
    submit.classList.add('busy');
    submit.querySelector('.ls-label').textContent = submit.dataset.busy;
    // Doppelklicks abfangen, ohne das Absenden selbst zu verhindern
    setTimeout(() => { submit.disabled = true; }, 0);
  });
}
