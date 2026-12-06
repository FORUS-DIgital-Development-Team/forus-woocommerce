(() => {
  for (const panel of document.querySelectorAll('.forus-shop-signin')) {
    const find = (name) => panel.querySelector('[data-' + name + ']');
    const start = find('start'), cancel = find('cancel'), finish = find('finish');
    const status = panel.querySelector('[role="status"]'), qr = find('qr');
    const password = find('password');
    const openApp = find('open-app');
    if (!window.crypto?.getRandomValues || typeof window.qrcode !== 'function') continue;
    let current;
    start.hidden = false;

    async function request(attempt, action) {
      const response = await fetch(panel.dataset.endpoint, {
        method: 'POST', credentials: 'same-origin', cache: 'no-store',
        headers: {'Content-Type': 'application/json', 'X-FORUS-Signin': '1'},
        body: JSON.stringify({action, id: attempt.id, tab: attempt.secret, page: Number(panel.dataset.page)})
      });
      const data = await response.json();
      if (!response.ok) throw new Error(data.error || 'Sign-in is unavailable. Try again.');
      return data;
    }

    function reset(message) {
      if (current) {
        clearTimeout(current.timer);
        clearTimeout(current.expiry);
      }
      current = null;
      qr.replaceChildren();
      status.textContent = message;
      start.disabled = false;
      finish.hidden = cancel.hidden = true;
      openApp.hidden = true;
      openApp.removeAttribute('href');
    }

    async function poll(attempt) {
      if (attempt !== current) return;
      try {
        const data = await request(attempt, 'poll');
        if (current !== attempt) return;
        if (data.account) {
          qr.replaceChildren();
          openApp.hidden = true;
          status.textContent = 'Approved for ' + data.account + '. Continue if this is your account.';
          finish.hidden = false;
          finish.focus();
        } else {
          attempt.timer = setTimeout(() => poll(attempt), 1000 * Math.max(1, data.wait));
        }
      } catch (error) {
        if (current !== attempt) return;
        if (error instanceof TypeError) {
          status.textContent = 'Checking sign-in…';
          attempt.timer = setTimeout(() => poll(attempt), 5000);
        } else reset(error.message);
      }
    }

    start.addEventListener('click', async () => {
      start.disabled = true;
      status.textContent = 'Getting your code…';
      const bytes = crypto.getRandomValues(new Uint8Array(32));
      const attempt = {secret: Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('')};
      current = attempt;
      try {
        const data = await request(attempt, 'start');
        attempt.id = data.id;
        if (attempt !== current) return;
        const code = window.qrcode(0, 'M');
        code.addData(data.url);
        code.make();
        const img = new Image();
        img.src = code.createDataURL(5, 20);
        img.alt = 'Scan with your phone camera to sign in';
        img.style.maxWidth = '100%';
        qr.replaceChildren(img);
        if (data.app) {
          const ios = /iPhone|iPad|iPod/.test(navigator.userAgent) ||
            (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
          openApp.href = ios
            ? 'forusconnectstaging://shop-sign-in?request=' + encodeURIComponent(data.id)
            : data.url;
          openApp.hidden = false;
        }
        status.textContent = (data.app ? 'Scan in FORUS Staging. ' : 'Scan with your phone. ') +
          'Match code ' + data.code + ' and approve only a sign-in you started here.';
        cancel.hidden = false;
        attempt.expiry = setTimeout(() => {
          if (attempt === current) reset('This code has expired. Get a new code or use your password.');
        }, data.ttl * 1000);
        attempt.timer = setTimeout(() => poll(attempt), data.wait * 1000);
      } catch (error) {
        if (attempt === current) reset(error.message);
      }
    });

    async function abandon() {
      const attempt = current;
      reset('Sign-in cancelled.');
      if (attempt?.id) await request(attempt, 'cancel').catch(() => {});
    }
    cancel.addEventListener('click', async () => { await abandon(); start.focus(); });
    password.addEventListener('click', async event => {
      if (!current) return;
      event.preventDefault();
      await abandon();
      location.assign(password.href);
    });
    finish.addEventListener('click', async () => {
      const attempt = current;
      if (!attempt) return;
      finish.disabled = true;
      try {
        const data = await request(attempt, 'finish');
        if (current === attempt) location.assign(data.location);
      } catch (error) { reset(error.message); }
      finally { finish.disabled = false; }
    });
    // The browser may be suspended while the member approves in the app.
    window.addEventListener('pageshow', event => {
      if (event.persisted && current?.id && finish.hidden) {
        clearTimeout(current.timer);
        void poll(current);
      }
    });
  }
})();

