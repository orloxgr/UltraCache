(function(){
  if (window.__ultracacheMailerLiteLazyNonceV1) { return; }
  window.__ultracacheMailerLiteLazyNonceV1 = true;

  var realFetch = window.fetch;
  if (typeof realFetch !== 'function') { return; }

  var config = window.ultracacheMailerLiteLazyNonceConfig || {};
  var ajaxUrl = config.ajaxUrl || '';
  var refreshStarted = false;

  function normalizeEndpointUrl(url) {
    try {
      return (new URL(String(url || ''), window.location.href)).href.split('#')[0];
    } catch (e) {
      return String(url || '').split('#')[0];
    }
  }

  function isConfiguredAjaxEndpoint(url) {
    if (!url || !ajaxUrl) { return false; }
    return normalizeEndpointUrl(url) === normalizeEndpointUrl(ajaxUrl);
  }

  function getRequestUrl(input) {
    try {
      if (typeof input === 'string') { return input; }
      if (input && typeof input.url === 'string') { return input.url; }
      if (input && typeof input.href === 'string') { return input.href; }
    } catch (e) {}
    return '';
  }

  function cachedRequestNonce(input, init) {
    if (!isConfiguredAjaxEndpoint(getRequestUrl(input)) || typeof window.Response !== 'function') { return ''; }
    try {
      if ((init.signal && init.signal.aborted) || (!Object.prototype.hasOwnProperty.call(init, 'signal') && input && input.signal && input.signal.aborted)) { return ''; }
      var method = String(init.method || (input && input.method) || 'GET').toUpperCase();
      if (method !== 'POST' || !Object.prototype.hasOwnProperty.call(init, 'body')) { return ''; }
      // Request-owned streams and unsupported bodies retain native Fetch
      // consumption, rejection and abort behavior. Inspect only explicit forms.
      var body = init.body;
      var headers = new window.Headers(init.headers || (input && input.headers) || {});
      var contentType = String(headers.get('Content-Type') || '').toLowerCase();
      var params = null;
      if (typeof FormData !== 'undefined' && body instanceof FormData) {
        if (contentType && contentType.indexOf('multipart/form-data') !== 0) { return ''; }
        params = body;
      } else if (typeof URLSearchParams !== 'undefined' && body instanceof URLSearchParams) {
        if (contentType && contentType.indexOf('application/x-www-form-urlencoded') !== 0) { return ''; }
        params = body;
      } else if (typeof body === 'string' && contentType.indexOf('application/x-www-form-urlencoded') === 0) {
        params = new URLSearchParams(body);
      }
      if (!params) { return ''; }
      var actions = params.getAll('action');
      var nonces = params.getAll('ml_nonce');
      if (actions.length !== 1 || actions[0] !== 'ml_create_nonce' || nonces.length !== 1 || typeof nonces[0] !== 'string') { return ''; }
      return nonces[0];
    } catch (e) { return ''; }
  }

  function fakeNonceResponse(nonce) {
    return Promise.resolve(new window.Response(JSON.stringify({ success: true, data: { ml_nonce: nonce } }), {
      status: 200, headers: { 'Content-Type': 'application/json; charset=UTF-8' }
    }));
  }

  function formLooksLikeMailerLite(form) {
    if (!form || !form.querySelector || !form.querySelector('input[name="ml_nonce"]')) { return false; }
    try {
      return !!(form.closest('[id^="mailerlite-form_"]') || form.closest('[data-temp-id]') || form.querySelector('.mailerlite-subscribe-submit') || form.querySelector('[class*="mailerlite"]'));
    } catch (e) {
      return true;
    }
  }

  function findFormFromTarget(target) {
    try {
      if (target && target.closest) {
        var form = target.closest('form');
        if (form && formLooksLikeMailerLite(form)) { return form; }
      }
    } catch (e) {}
    return null;
  }

  function setSubmitDisabled(form, disabled) {
    try {
      var snapshot = form.__ultracacheMlDisabledSnapshot;
      if (disabled) {
        if (snapshot) { return; }
        snapshot = [];
        var buttons = form.querySelectorAll('.mailerlite-subscribe-submit, button[type="submit"], input[type="submit"]');
        for (var i = 0; i < buttons.length; i++) { snapshot.push({ button: buttons[i], disabled: buttons[i].disabled }); }
        form.__ultracacheMlDisabledSnapshot = snapshot;
        snapshot.forEach(function (item) { item.button.disabled = true; });
        if (typeof window.MutationObserver === 'function') {
          var observeChanges = function (records) {
            records.forEach(function (record) {
              snapshot.forEach(function (item) { if (record.target === item.button) { item.changed = true; } });
            });
          };
          var observer = new window.MutationObserver(observeChanges);
          snapshot.forEach(function (item) { observer.observe(item.button, { attributes: true, attributeFilter: ['disabled'] }); });
          form.__ultracacheMlDisabledObserver = { observer: observer, collect: observeChanges };
        }
      } else if (snapshot) {
        var observation = form.__ultracacheMlDisabledObserver;
        if (observation) {
          observation.collect(observation.observer.takeRecords());
          observation.observer.disconnect();
          delete form.__ultracacheMlDisabledObserver;
        }
        snapshot.forEach(function (item) { if (!item.changed && item.button.disabled) { item.button.disabled = item.disabled; } });
        delete form.__ultracacheMlDisabledSnapshot;
      }
    } catch (e) {}
  }

  function refreshFormNonce(form) {
    if (!formLooksLikeMailerLite(form)) { return Promise.resolve(false); }
    if (form.__ultracacheMlNonceRefreshing) { return form.__ultracacheMlNonceRefreshing; }

    var input = form.querySelector('input[name="ml_nonce"]');
    if (!input) { return Promise.resolve(false); }

    var url = ajaxUrl;
    if (!url) { return Promise.resolve(false); }
    var body = new URLSearchParams();
    body.append('action', 'ml_create_nonce');
    body.append('ml_nonce', input.value || '');

    form.__ultracacheMlNonceRefreshing = realFetch.call(window, url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body
    }).then(function(response){
      return response.json();
    }).then(function(json){
      if (json && json.success && json.data && json.data.ml_nonce) {
        input.value = json.data.ml_nonce;
        form.__ultracacheMlNonceReady = true;
        setSubmitDisabled(form, false);
        return true;
      }
      return false;
    }).catch(function(){
      return false;
    }).then(function(ok){
      form.__ultracacheMlNonceRefreshing = null;
      return ok;
    });

    return form.__ultracacheMlNonceRefreshing;
  }

  window.fetch = function(input, init) {
    var nonce = cachedRequestNonce(input, init || {});
    if (nonce) { return fakeNonceResponse(nonce); }
    return realFetch.apply(this, arguments);
  };

  function maybeRefreshFromInteraction(event) {
    var form = findFormFromTarget(event && event.target ? event.target : null);
    if (!form || form.__ultracacheMlNonceReady || refreshStarted) { return; }
    refreshStarted = true;
    refreshFormNonce(form).then(function(){ refreshStarted = false; });
  }

  document.addEventListener('focusin', maybeRefreshFromInteraction, true);
  document.addEventListener('pointerdown', maybeRefreshFromInteraction, true);
  document.addEventListener('touchstart', maybeRefreshFromInteraction, true);
  document.addEventListener('keydown', maybeRefreshFromInteraction, true);

  document.addEventListener('submit', function(event){
    var form = event && event.target ? event.target : null;
    if (!formLooksLikeMailerLite(form)) { return; }
    if (form.__ultracacheMlNonceReady) {
      // A newer native submit supersedes an older queued automatic replay.
      form.__ultracacheMlSubmissionPending = false;
      return;
    }

    event.preventDefault();
    event.stopImmediatePropagation();
    if (form.__ultracacheMlSubmissionPending) { return; }
    form.__ultracacheMlSubmissionPending = true;
    var submitter = event.submitter || null;
    setSubmitDisabled(form, true);

    refreshFormNonce(form).then(function(ok){
      if (!ok) {
        form.__ultracacheMlSubmissionPending = false;
        setSubmitDisabled(form, false);
        return;
      }
      setTimeout(function(){
        if (!form.__ultracacheMlSubmissionPending) { return; }
        form.__ultracacheMlSubmissionPending = false;
        if (form.isConnected === false || (submitter && (submitter.form !== form || submitter.disabled || !/^(submit|image)$/.test(String(submitter.type || '').toLowerCase())))) { return; }
        if (typeof form.requestSubmit === 'function') {
          form.requestSubmit(submitter || undefined);
        } else {
          var submitEvent;
          if (typeof window.SubmitEvent === 'function') {
            submitEvent = new window.SubmitEvent('submit', { bubbles: true, cancelable: true, submitter: submitter });
          } else {
            submitEvent = document.createEvent('Event');
            submitEvent.initEvent('submit', true, true);
            if (submitter) { Object.defineProperty(submitEvent, 'submitter', { value: submitter }); }
          }
          form.dispatchEvent(submitEvent);
        }
      }, 0);
    });
  }, true);
})();
