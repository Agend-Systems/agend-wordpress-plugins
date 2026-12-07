(function () {
  'use strict';

  const selector = '[data-agend-form]';
  const initialised = new WeakSet();

  function fieldValue(field) {
    switch (field.dataset.fieldType) {
      case 'hidden':
        return field.value;
      case 'checkbox':
      case 'consent':
        return field.querySelector('input').checked;
      case 'checkboxes':
        return Array.from(field.querySelectorAll('input:checked'), (input) => input.value);
      case 'radio':
        return field.querySelector('input:checked')?.value ?? '';
      case 'name':
        return Object.fromEntries(
          Array.from(field.querySelectorAll('input[data-part]'), (input) => [input.dataset.part, input.value])
        );
      default:
        return field.querySelector('input, textarea, select').value;
    }
  }

  function displayFieldErrors(fields, errors = {}) {
    let firstInvalid = null;
    fields.forEach((field) => {
      const target = field.querySelector('[data-agend-form-error]');
      if (!target) {
        return;
      }

      const message = errors[field.dataset.fieldId] ?? '';
      target.textContent = message;
      target.hidden = !message;

      for (const control of field.querySelectorAll('input, textarea, select')) {
        if (message) {
          control.setAttribute('aria-invalid', 'true');
          firstInvalid ??= control;
        } else {
          control.removeAttribute('aria-invalid');
        }
      }
    });
    return firstInvalid;
  }

  function setup(root) {
    if (initialised.has(root)) {
      return;
    }
    initialised.add(root);

    const form = root.querySelector('form');
    const button = form.querySelector('button[type="submit"]');
    const status = root.querySelector('[data-agend-form-status]');
    const confirmation = root.querySelector('[data-agend-form-confirmation]');
    const holder = root.querySelector('[data-agend-form-captcha]');
    const fields = Array.from(form.querySelectorAll('[data-field-id]'));
    const captcha = window.AgendAppsCaptcha.setup(holder, { provider: 'turnstile', siteKey: root.dataset.siteKey });
    const { __ } = window.wp.i18n;
    let busy = false;
    let complete = false;

    function showStatus(message) {
      status.textContent = message;
      status.hidden = !message;
    }

    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (busy || complete) {
        return;
      }
      busy = true;
      button.disabled = true;
      form.setAttribute('aria-busy', 'true');
      showStatus('');
      displayFieldErrors(fields);

      let requested = false;
      try {
        const token = await captcha.tokenWhenReady(2000);
        if (!token) {
          showStatus(__('Complete the security check and try again.', 'agend-apps-core'));
          return;
        }

        const headers = { 'Content-Type': 'application/json' };
        if (root.dataset.nonce) {
          headers['X-WP-Nonce'] = root.dataset.nonce;
        }

        requested = true;
        const response = await fetch(root.dataset.endpoint, {
          method: 'POST',
          credentials: 'same-origin',
          headers,
          body: JSON.stringify({
            values: Object.fromEntries(fields.map((field) => [field.dataset.fieldId, fieldValue(field)])),
            turnstile_token: token,
          }),
        });
        const result = await response.json();

        if (!response.ok) {
          const invalid = displayFieldErrors(fields, result.fields);
          if (invalid) {
            invalid.focus();
          } else if (result.code === 'rest_cookie_invalid_nonce') {
            showStatus(__('Your session has expired. Reload this page to continue.', 'agend-apps-core'));
          } else {
            showStatus(result.message || __('We could not submit the form. Please try again.', 'agend-apps-core'));
          }
          return;
        }

        const confirmed = result.data.confirmation;
        complete = true;

        if (confirmed.mode === 'redirect') {
          const url = confirmed.redirect_url;
          if (typeof url === 'string' && /^https:\/\//i.test(url)) {
            window.location.assign(url);
            return;
          }
        }

        form.hidden = true;
        confirmation.textContent = confirmed.message || __('Thank you. Your form was submitted.', 'agend-apps-core');
        confirmation.hidden = false;
        confirmation.focus();
      } catch (error) {
        showStatus(__('We could not submit the form. Please try again.', 'agend-apps-core'));
      } finally {
        busy = false;
        button.disabled = complete;
        form.removeAttribute('aria-busy');
        if (requested && !complete) {
          captcha.reset();
        }
      }
    });

    button.disabled = false;
  }

  function initialise(container) {
    container.querySelectorAll(selector).forEach(setup);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => initialise(document));
  } else {
    initialise(document);
  }

  if (window.jQuery) {
    window.jQuery(window).on('elementor/frontend/init', () => {
      window.elementorFrontend.hooks.addAction('frontend/element_ready/agend-form.default', ($element) => {
        initialise($element[0]);
      });
    });
  }
})();
