/**
 * Agend Events widget — frontend renderer.
 *
 * One widget, connected client-side states (SPEC-INFRA-EVT-001 Decision 2.1):
 *  - catalogue: searchable/filterable grid (US-EVT.1/2)
 *  - detail:    single-event landing view (US-EVT.4)
 * State transitions happen without a WordPress reload. Every event is deep
 * linkable via ?agend_event=<slug> (US-EVT.5). Data comes from the Agend Apps
 * Core REST proxy (/wp-json/agend-apps/v1/events...).
 */
(function () {
  'use strict';

  var MONTHS = [
    'JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN',
    'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC',
  ];

  var TYPE_LABELS = {
    physical: 'In-Person',
    virtual: 'Online',
    hybrid: 'Hybrid',
  };

  var DEEP_LINK_PARAM = 'agend_event';
  var MAX_SEATS_PER_BOOKING = 20;
  var PAY_PARAM = 'agend_pay';

  // The gateway's attendee answer limits (POST /v1/events/{slug}/register and
  // the cart attendee schema): per seat at most 100 answers, each key up to
  // 100 characters, each text value up to 5000 characters and each list up to
  // 100 items. Checked here so a visitor sees the problem on the field rather
  // than as a refused booking.
  var MAX_ANSWERS_PER_SEAT = 100;
  var MAX_ANSWER_KEY_LENGTH = 100;
  var MAX_ANSWER_TEXT_LENGTH = 5000;
  var MAX_ANSWER_LIST_ITEMS = 100;

  // The gateway reports this reason (error.details.reason) on register, pay
  // and cart when the organisation does not accept guest bookings.
  var GUEST_SIGN_IN_REASON = 'guest_event_sign_in_required';

  // A capacity at or above this is the gateway's "unlimited" sentinel, never a
  // real count. The API sends isUnlimited with it; this is the fallback when a
  // response predates that flag.
  var UNLIMITED_CAPACITY_SENTINEL = 1000000;

  // The organisation timezone (IANA name, from cfg.timezone) — the FALLBACK for
  // rendering event times when an event carries no timezone of its own. Event
  // times are a fixed wall-clock in the event's own locale, so the event's
  // timezone (event.timezone) is preferred; this org value, then the viewer's
  // local timezone, apply only when it is absent or a manual offset Intl
  // rejects.
  var orgTimeZone = '';

  function restBase() {
    return (window.agendApps && window.agendApps.restUrl) || '/wp-json/agend-apps/v1/';
  }

  function nonce() {
    return (window.agendApps && window.agendApps.nonce) || '';
  }

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) {
      node.className = className;
    }
    if (text !== undefined && text !== null) {
      node.textContent = String(text);
    }
    return node;
  }

  function apiGet(path, params) {
    return apiGetFrom(restBase(), path, params);
  }

  // Same query serialisation against another REST base (the plugin's own
  // card-fragment namespace).
  function apiGetFrom(base, path, params) {
    var url = String(base || '').replace(/\/$/, '') + path;
    var qs = [];
    Object.keys(params || {}).forEach(function (key) {
      var value = params[key];
      if (value === undefined || value === null || value === '') {
        return;
      }
      // Arrays serialise PHP-style (`key[]=a&key[]=b`) so the WP REST proxy
      // parses them back into arrays before forwarding to the gateway.
      if (Array.isArray(value)) {
        value.forEach(function (item) {
          if (item !== undefined && item !== null && item !== '') {
            qs.push(encodeURIComponent(key) + '[]=' + encodeURIComponent(item));
          }
        });
        return;
      }
      qs.push(encodeURIComponent(key) + '=' + encodeURIComponent(value));
    });
    if (qs.length) {
      // The REST base already carries a query string on a site with plain
      // permalinks (index.php?rest_route=...), so join with & there.
      url += (url.indexOf('?') === -1 ? '?' : '&') + qs.join('&');
    }
    return fetch(url, {
      headers: nonce() ? { 'X-WP-Nonce': nonce() } : {},
    }).then(function (res) {
      return res.json();
    });
  }

  function apiPost(path, body) {
    var url = restBase().replace(/\/$/, '') + path;
    var headers = { 'Content-Type': 'application/json' };
    if (nonce()) {
      headers['X-WP-Nonce'] = nonce();
    }
    return fetch(url, {
      method: 'POST',
      headers: headers,
      body: JSON.stringify(body || {}),
    }).then(function (res) {
      return res.json();
    });
  }

  // The gateway's error from a proxied response, or null when the body is not
  // an error. The WordPress REST proxy returns a refused call as
  // { code, message, data: { status_code, body: { error } } }; a body that
  // carries the gateway envelope directly has { success: false, error }.
  // Returns { status, code, message, details }.
  function gatewayError(body) {
    if (!body || typeof body !== 'object') return null;
    var data = body.data && typeof body.data === 'object' ? body.data : null;
    var upstream = data && data.body && typeof data.body === 'object' ? data.body.error : null;
    if (upstream && typeof upstream === 'object') {
      return {
        status: data.status_code,
        code: upstream.code || body.code || '',
        message: upstream.message || body.message || '',
        details: upstream.details && typeof upstream.details === 'object' ? upstream.details : {},
      };
    }
    if (body.error && typeof body.error === 'object') {
      return {
        status: body.status_code,
        code: body.error.code || '',
        message: body.error.message || '',
        details: body.error.details && typeof body.error.details === 'object' ? body.error.details : {},
      };
    }
    if (body.success === false || (typeof body.code === 'string' && data && data.status_code)) {
      return {
        status: data && data.status_code,
        code: body.code || '',
        message: body.message || '',
        details: {},
      };
    }
    return null;
  }

  function bookingError(failure, fallback, lineId) {
    var error = new Error((failure && failure.message) || fallback);
    error.gateway = failure || null;
    if (lineId !== undefined) error.lineId = lineId;
    return error;
  }

  function unwrapList(body) {
    if (body && Array.isArray(body.data)) {
      return { items: body.data, pagination: (body.meta && body.meta.pagination) || null };
    }
    if (Array.isArray(body)) {
      return { items: body, pagination: null };
    }
    return { items: [], pagination: null };
  }

  // Request headers for the shop cart endpoints. Prefers the shop's
  // AgendCartSession helper (WP REST nonce + guest cart session token); falls
  // back to the nonce alone when the shop script is somehow unavailable.
  function cartHeaders() {
    if (window.AgendCartSession && typeof window.AgendCartSession.getHeaders === 'function') {
      return window.AgendCartSession.getHeaders();
    }
    return nonce() ? { 'X-WP-Nonce': nonce() } : {};
  }

  // Adds a single product line to the Agend Apps Shop cart, mirroring the
  // shop's own Add to Cart widget: on success it persists any returned guest
  // session token so an anonymous cart survives across requests. Resolves with
  // the response payload, or rejects with an Error carrying the gateway message
  // on a non-200 response.
  function cartAddItem(productType, productId, quantity, attendees) {
    var headers = cartHeaders();
    headers['Content-Type'] = 'application/json';
    var url = restBase().replace(/\/$/, '') + '/cart/items';
    var payload = { productType: productType, productId: productId, quantity: quantity };
    // Attendee assignments are optional; only include them when at least one
    // seat was captured. The gateway validates each attendee against the
    // ticket's event attendee-field definitions and defaults uncaptured seats
    // to the buyer at fulfilment.
    if (Array.isArray(attendees) && attendees.length) {
      payload.attendees = attendees;
    }
    return fetch(url, {
      method: 'POST',
      headers: headers,
      body: JSON.stringify(payload),
    }).then(function (res) {
      return res.json().then(function (body) {
        return { status: res.status, body: body, data: body && body.data };
      });
    }).then(function (result) {
      if (result.status !== 200) {
        var failure = gatewayError(result.body) || { code: '', message: '', details: {} };
        var error = new Error(failure.message || 'Unable to add to cart. Please try again.');
        error.gateway = failure;
        throw error;
      }
      if (result.data && result.data.guestSessionToken && window.AgendCartSession) {
        window.AgendCartSession.setToken(result.data.guestSessionToken);
      }
      return result.data;
    });
  }

  // Maps a registration line's per-seat rows to the cart attendee shape. A seat
  // with both a name and email is transmitted as a `named` attendee (the cart
  // schema requires an email or contact for a named attendee); any other seat
  // is `unnamed` and defaults to the buyer at fulfilment. A seat's attendee
  // question answers travel as `custom_fields`, keyed by field key, which the
  // gateway validates against the event's attendee fields and copies onto the
  // registration at fulfilment. Returns undefined when no seat carries a name
  // or an answer, so the line is added without attendee data.
  function cartAttendeesForLine(line, fields) {
    var rows = (line && line.attendeeRows) || [];
    var anyDetail = false;
    var attendees = rows.map(function (row) {
      var first = ((row && row.firstName) || '').trim();
      var last = ((row && row.lastName) || '').trim();
      var email = ((row && row.email) || '').trim();
      var attendee = { beneficiary_type: 'unnamed' };
      if (first && last && email) {
        anyDetail = true;
        attendee = {
          beneficiary_type: 'named',
          beneficiary_name: first + ' ' + last,
          beneficiary_first_name: first,
          beneficiary_last_name: last,
          beneficiary_email: email,
        };
      }
      var answers = seatAnswers(fields, row && row.answers);
      if (answers) {
        anyDetail = true;
        attendee.custom_fields = answers;
      }
      return attendee;
    });
    return anyDetail ? attendees : undefined;
  }

  // Attendee questions (SPEC-EVENTS-20261202-run-a-simple-event US-2.4). The
  // event's active attendee fields, in their configured order. A failed or
  // empty load yields no fields, so the booking behaves as it did before
  // questions existed.
  var MULTI_CHOICE_FIELD_TYPES = { multi_select: true, checkbox_group: true };
  var BOOLEAN_FIELD_TYPES = { checkbox: true, toggle: true };
  var INPUT_FIELD_TYPES = {
    text: 'text',
    email: 'email',
    phone: 'tel',
    url: 'url',
    number: 'number',
    date: 'date',
    datetime: 'datetime-local',
  };
  var fieldIdCounter = 0;

  function attendeeFieldsFrom(body) {
    return unwrapList(body).items
      .filter(function (field) {
        // A key longer than the gateway accepts could never be answered.
        return field && typeof field.field_key === 'string' && field.field_key &&
          field.field_key.length <= MAX_ANSWER_KEY_LENGTH && field.is_active !== false;
      })
      .map(function (field, index) {
        return { field: field, index: index };
      })
      .sort(function (a, b) {
        var order = (Number(a.field.sort_order) || 0) - (Number(b.field.sort_order) || 0);
        return order || a.index - b.index;
      })
      .map(function (entry) {
        return entry.field;
      });
  }

  function loadAttendeeFields(slug) {
    return apiGet('/events/' + encodeURIComponent(slug) + '/attendee-fields', {})
      .then(attendeeFieldsFrom)
      .catch(function () {
        return [];
      });
  }

  function fieldOptions(field) {
    return (Array.isArray(field.options) ? field.options : []).filter(function (option) {
      return option && option.value !== undefined && option.value !== null;
    });
  }

  function isBlankAnswer(value) {
    if (value === undefined || value === null) return true;
    if (typeof value === 'string') return value.trim() === '';
    if (Array.isArray(value)) return value.length === 0;
    return false;
  }

  // The answers to send for one seat, in the value shape each field type
  // validates against, or undefined when the seat answered nothing.
  function seatAnswers(fields, answers) {
    var out = {};
    var any = false;
    var count = 0;
    (fields || []).forEach(function (field) {
      var value = answers ? answers[field.field_key] : undefined;
      if (isBlankAnswer(value) || count >= MAX_ANSWERS_PER_SEAT) return;
      if (field.field_type === 'number') {
        value = Number(value);
        if (isNaN(value)) return;
      } else if (field.field_type === 'array' && typeof value === 'string') {
        value = value.split(',').map(function (part) { return part.trim(); }).filter(Boolean);
        if (!value.length) return;
      } else if (typeof value === 'string') {
        value = value.trim();
      }
      out[field.field_key] = value;
      any = true;
      count++;
    });
    return any ? out : undefined;
  }

  // Why one seat's answer to a question would be refused, or '' when it is
  // fine. Mirrors the gateway: a required question needs an answer, a
  // required tick box must be ticked (a required toggle accepts either
  // answer), text stays within 5000 characters and a list within 100 items.
  function answerProblem(field, value) {
    if (field.field_type === 'checkbox') {
      return field.is_required && value !== true ? 'Tick this box to continue.' : '';
    }
    if (BOOLEAN_FIELD_TYPES[field.field_type]) return '';
    if (isBlankAnswer(value)) {
      return field.is_required ? 'Answer this question to continue.' : '';
    }
    if (typeof value === 'string' && value.length > MAX_ANSWER_TEXT_LENGTH) {
      return 'Keep this answer to ' + MAX_ANSWER_TEXT_LENGTH + ' characters or fewer.';
    }
    var items = Array.isArray(value) ? value
      : (field.field_type === 'array' && typeof value === 'string'
        ? value.split(',').filter(function (part) { return part.trim(); })
        : null);
    if (items && items.length > MAX_ANSWER_LIST_ITEMS) {
      return 'Choose or enter no more than ' + MAX_ANSWER_LIST_ITEMS + ' items.';
    }
    return '';
  }

  function choiceInput(type, name, option, checked, onChange) {
    var wrap = el('label', 'agend-ev-reg__choice');
    var input = el('input');
    input.type = type;
    input.name = name;
    input.value = String(option.value);
    input.checked = checked;
    input.addEventListener('change', onChange);
    wrap.appendChild(input);
    wrap.appendChild(el('span', null, option.label || option.value));
    return wrap;
  }

  var CAPTION_LINK = /\[([^\[\]\n]+)\]\(((?:[^()\s]|\([^()\s]*\))+)\)/g;

  // Only https:// and single-slash site paths become links; every other
  // target stays as the typed text so a caption can never carry a script URL.
  function safeCaptionHref(url) {
    if (/^\/(?![\/\\])/.test(url)) return url;
    if (!/^https:\/\//i.test(url)) return null;
    try {
      return new URL(url).protocol === 'https:' ? url : null;
    } catch (e) {
      return null;
    }
  }

  // Appends a checkbox caption to parent as text nodes and links, never HTML.
  function appendCaption(parent, text) {
    var last = 0;
    var match;
    CAPTION_LINK.lastIndex = 0;
    while ((match = CAPTION_LINK.exec(text)) !== null) {
      var href = safeCaptionHref(match[2]);
      if (!href) continue;
      if (match.index > last) parent.appendChild(document.createTextNode(text.slice(last, match.index)));
      var link = el('a', 'agend-ev-reg__check-link', match[1]);
      link.href = href;
      link.target = '_blank';
      link.rel = 'noopener noreferrer';
      parent.appendChild(link);
      last = match.index + match[0].length;
    }
    if (last < text.length) parent.appendChild(document.createTextNode(text.slice(last)));
  }

  // Renders one attendee question bound to a seat's answers object. Field
  // types the widget has no control for fall back to a text input. Returns
  // the wrapper plus a setError(message) the submit check uses for the inline
  // message.
  function renderAttendeeField(field, answers) {
    var id = 'agend-ev-q-' + (++fieldIdCounter);
    var type = field.field_type;
    var options = fieldOptions(field);
    var key = field.field_key;
    var wrap = el('div', 'agend-ev-reg__field agend-ev-reg__question');
    wrap.setAttribute('data-field-key', key);
    var labelText = (field.name || key) + (field.is_required ? ' *' : '');
    var help = field.help_text ? el('span', 'agend-ev-reg__field-help', field.help_text) : null;
    if (help) help.id = id + '-help';
    var error = el('span', 'agend-ev-reg__field-error');
    error.id = id + '-error';
    error.style.display = 'none';
    var describedBy = (help ? help.id + ' ' : '') + error.id;
    var control;
    var focusTarget;
    var row;

    if ((type === 'select' || type === 'multi_select') && options.length) {
      control = el('select', 'agend-ev-reg__input');
      control.id = id;
      control.multiple = type === 'multi_select';
      if (!control.multiple) {
        var placeholder = el('option', null, 'Select…');
        placeholder.value = '';
        control.appendChild(placeholder);
      }
      var current = answers[key];
      options.forEach(function (option) {
        var opt = el('option', null, option.label || option.value);
        opt.value = String(option.value);
        opt.selected = control.multiple
          ? Array.isArray(current) && current.indexOf(opt.value) !== -1
          : current === opt.value;
        control.appendChild(opt);
      });
      control.addEventListener('change', function () {
        answers[key] = control.multiple
          ? Array.prototype.filter.call(control.options, function (o) { return o.selected; }).map(function (o) { return o.value; })
          : control.value;
      });
      focusTarget = control;
    } else if ((type === 'radio' || type === 'checkbox_group') && options.length) {
      control = el('div', 'agend-ev-reg__choices');
      control.setAttribute('role', type === 'radio' ? 'radiogroup' : 'group');
      control.setAttribute('aria-labelledby', id + '-label');
      options.forEach(function (option) {
        var value = String(option.value);
        var isRadio = type === 'radio';
        var checked = isRadio
          ? answers[key] === value
          : Array.isArray(answers[key]) && answers[key].indexOf(value) !== -1;
        control.appendChild(choiceInput(isRadio ? 'radio' : 'checkbox', id, option, checked, function (e) {
          if (isRadio) {
            answers[key] = value;
            return;
          }
          var selected = Array.isArray(answers[key]) ? answers[key].slice() : [];
          var at = selected.indexOf(value);
          if (e.target.checked && at === -1) selected.push(value);
          if (!e.target.checked && at !== -1) selected.splice(at, 1);
          answers[key] = selected;
        }));
      });
      focusTarget = control.querySelector('input');
    } else if (BOOLEAN_FIELD_TYPES[type]) {
      control = el('input');
      control.type = 'checkbox';
      control.id = id;
      if (typeof answers[key] !== 'boolean') answers[key] = false;
      control.checked = answers[key];
      control.addEventListener('change', function () {
        answers[key] = control.checked;
      });
      focusTarget = control;
      var caption = typeof field.placeholder === 'string' ? field.placeholder : '';
      if (caption.trim()) {
        row = el('div', 'agend-ev-reg__check');
        var captionLabel = el('label', 'agend-ev-reg__check-caption');
        captionLabel.htmlFor = id;
        appendCaption(captionLabel, caption);
        row.appendChild(control);
        row.appendChild(captionLabel);
      }
    } else if (type === 'paragraph') {
      control = el('textarea', 'agend-ev-reg__input');
      control.id = id;
      control.rows = 3;
      control.maxLength = MAX_ANSWER_TEXT_LENGTH;
      control.value = answers[key] || '';
      control.addEventListener('input', function () {
        answers[key] = control.value;
      });
      focusTarget = control;
    } else {
      control = textInput(INPUT_FIELD_TYPES[type] || 'text');
      control.id = id;
      if (control.type !== 'number' && control.type !== 'date' && control.type !== 'datetime-local') {
        control.maxLength = MAX_ANSWER_TEXT_LENGTH;
      }
      control.value = answers[key] === undefined || answers[key] === null ? '' : String(answers[key]);
      control.addEventListener('input', function () {
        answers[key] = control.value;
      });
      focusTarget = control;
    }

    var label = el(control.tagName === 'DIV' ? 'span' : 'label', 'agend-ev-reg__field-label', labelText);
    label.id = id + '-label';
    if (control.tagName !== 'DIV') label.htmlFor = id;
    if (field.is_required) {
      (control.tagName === 'DIV' ? control : focusTarget).setAttribute('aria-required', 'true');
    }
    (control.tagName === 'DIV' ? control : focusTarget).setAttribute('aria-describedby', describedBy);
    wrap.appendChild(label);
    wrap.appendChild(row || control);
    if (help) wrap.appendChild(help);
    wrap.appendChild(error);

    return {
      node: wrap,
      field: field,
      setError: function (message) {
        var target = control.tagName === 'DIV' ? control : focusTarget;
        if (message) {
          error.textContent = message;
          error.style.display = '';
          target.setAttribute('aria-invalid', 'true');
        } else {
          error.textContent = '';
          error.style.display = 'none';
          target.removeAttribute('aria-invalid');
        }
      },
      focus: function () {
        if (focusTarget) focusTarget.focus();
      },
    };
  }

  // Theme tokens in site config are either hex (#RRGGBB) or shadcn-style HSL
  // triplets ("230 37% 16%"); normalise both to a CSS colour value.
  function normaliseColour(value) {
    if (typeof value !== 'string' || !value) {
      return null;
    }
    if (value.charAt(0) === '#' || value.indexOf('(') !== -1) {
      return value;
    }
    if (/^\d/.test(value) && value.indexOf('%') !== -1) {
      return 'hsl(' + value + ')';
    }
    return value;
  }

  // Applies the connected account's published theme (fonts/colours) to the
  // widget root when inheritance is enabled (US-EVT.8/9). Fire-and-forget: the
  // CSS custom properties update live once the config resolves.
  function applySiteTheme(root, cfg) {
    if (!cfg.theme || cfg.theme.siteConfig === false || (!cfg.theme.inheritFonts && cfg.theme.colourSource !== 'agend')) {
      return;
    }
    apiGet('/sites/config', {}).then(function (body) {
      var config = unwrapOne(body);
      if (!config) {
        return;
      }
      var theme = config.theme || {};
      if (cfg.theme.colourSource === 'agend' && theme.colors) {
        var c = theme.colors;
        var heading = normaliseColour(c.primary || c.navy || c.foreground);
        var body2 = normaliseColour(c.foreground || c.body);
        var accent = normaliseColour(c.accent || c.coral || c.ring);
        if (heading) {
          root.style.setProperty('--agend-ev-heading', heading);
        }
        if (body2) {
          root.style.setProperty('--agend-ev-body', body2);
        }
        if (accent) {
          root.style.setProperty('--agend-ev-accent', accent);
          root.style.setProperty('--agend-ev-button', accent);
        }
      }
      if (cfg.theme.inheritFonts && theme.fonts) {
        if (theme.fonts.heading) {
          root.style.setProperty('--agend-ev-font-heading', '"' + theme.fonts.heading + '", sans-serif');
        }
        if (theme.fonts.body) {
          root.style.setProperty('--agend-ev-font-body', '"' + theme.fonts.body + '", sans-serif');
        }
      }
    }).catch(function () {
      /* site config unavailable — fall back to the editor colours */
    });
  }

  function unwrapOne(body) {
    if (body && body.data && !Array.isArray(body.data)) {
      return body.data;
    }
    if (body && body.success === false) {
      return null;
    }
    return body || null;
  }

  function formatPrice(value) {
    var num = typeof value === 'string' ? parseFloat(value) : value;
    if (num === null || num === undefined || isNaN(num)) {
      return null;
    }
    return num === 0 ? 'FREE' : '$' + num.toFixed(2);
  }

  function truncate(text, length) {
    if (!text) {
      return '';
    }
    return text.length <= length ? text : text.slice(0, length).replace(/\s+\S*$/, '') + '…';
  }

  // Reduce (possibly HTML) rich text to plain text for card excerpts.
  // Parsed in a DOMParser document, which has no browsing context: its scripts
  // never run and its images never load, so an onerror handler in API text
  // cannot fire. innerHTML on an element of this document would run it.
  function stripHtml(html) {
    if (!html) {
      return '';
    }
    var text;
    try {
      text = new window.DOMParser().parseFromString(String(html), 'text/html').body.textContent;
    } catch (error) {
      text = dropTags(String(html));
    }
    return (text || '').replace(/\s+/g, ' ').trim();
  }

  // Replaces each `<...>` with a space in one pass. A `<` with no `>` after it
  // stays as text, and so does everything after it, since no tag can close.
  function dropTags(html) {
    var out = '';
    var from = 0;
    while (from < html.length) {
      var open = html.indexOf('<', from);
      var close = open === -1 ? -1 : html.indexOf('>', open);
      if (close === -1) {
        return out + html.slice(from);
      }
      out += html.slice(from, open) + ' ';
      from = close + 1;
    }
    return out;
  }

  // Render semi-trusted CMS rich text (event descriptions authored by
  // association staff) as HTML, after stripping active content: script/style/
  // iframe/link/meta elements, inline event handlers, and javascript: URLs.
  // Allowlist mirrors the server-side sanitiser (@agend/lms/utils/sanitize-html
  // + the WP proxy's wp_kses_post) so the three layers agree on what safe rich
  // text looks like.
  var SAFE_TAGS = [
    'div', 'span', 'p', 'br', 'hr',
    'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
    'strong', 'b', 'em', 'i', 'u', 'strike', 's', 'del', 'ins', 'mark', 'sub', 'sup', 'small',
    'ul', 'ol', 'li',
    'a',
    'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption',
    'blockquote', 'q', 'cite',
    'code', 'pre', 'kbd', 'samp',
    'img',
    'figure', 'figcaption', 'details', 'summary',
  ];
  var SAFE_ATTR = [
    'href', 'target', 'rel', 'class', 'id',
    'colspan', 'rowspan', 'scope', 'align', 'valign',
    'src', 'alt', 'width', 'height', 'loading',
  ];

  // Renders semi-trusted CMS rich text (association-authored event/course
  // descriptions) as HTML. Defence-in-depth: even though the gateway and the
  // WP proxy sanitise upstream, this is the final gate before innerHTML. Uses
  // the vendored DOMPurify (Cure53); if for any reason it is unavailable, it
  // fails CLOSED to plain text rather than trusting the input.
  function setSafeHtml(node, html) {
    if (!html) {
      node.textContent = '';
      return;
    }
    if (window.DOMPurify && typeof window.DOMPurify.sanitize === 'function') {
      node.innerHTML = window.DOMPurify.sanitize(html, {
        ALLOWED_TAGS: SAFE_TAGS,
        ALLOWED_ATTR: SAFE_ATTR,
        ALLOW_DATA_ATTR: false,
        FORBID_TAGS: ['style', 'script', 'iframe', 'form', 'input', 'button', 'object', 'embed'],
      });
      return;
    }
    // Fail closed: no sanitiser, no HTML.
    node.textContent = stripHtml(html);
  }

  // Event times are shown in the event's own timezone (event.timezone), which
  // is the authoritative wall-clock for the event. The org timezone is the
  // fallback, then the viewer's local timezone. Resolves to '' when neither is
  // set so Intl uses the local timezone.
  function eventZone(tz) {
    return tz || orgTimeZone || '';
  }

  // Merges a timezone into Intl options when one is resolved.
  function tzOpts(opts, tz) {
    var zone = eventZone(tz);
    return zone ? Object.assign({}, opts, { timeZone: zone }) : opts;
  }

  // Locale date/time in the given timezone, falling back to the viewer's local
  // timezone when none resolves or the value is not a zone Intl accepts (e.g. a
  // manual "+10:00" offset).
  function localeDate(iso, opts, tz) {
    var d = new Date(iso);
    try {
      return d.toLocaleDateString('en-AU', tzOpts(opts, tz));
    } catch (e) {
      return d.toLocaleDateString('en-AU', opts);
    }
  }

  function localeTime(iso, opts, tz) {
    var d = new Date(iso);
    try {
      return d.toLocaleTimeString('en-AU', tzOpts(opts, tz));
    } catch (e) {
      return d.toLocaleTimeString('en-AU', opts);
    }
  }

  // Short timezone abbreviation (e.g. "AEST") for the resolved zone, so times
  // shown in a zone other than the viewer's are not ambiguous. Empty when no
  // explicit zone resolves (the time is then in the viewer's own timezone).
  function zoneLabel(iso, tz) {
    if (!eventZone(tz)) {
      return '';
    }
    try {
      var parts = new Intl.DateTimeFormat('en-AU', tzOpts({ hour: 'numeric', timeZoneName: 'short' }, tz)).formatToParts(new Date(iso));
      for (var i = 0; i < parts.length; i++) {
        if (parts[i].type === 'timeZoneName') {
          return parts[i].value;
        }
      }
    } catch (e) {
      /* invalid timeZone — no label */
    }
    return '';
  }

  // The calendar day and month index for an ISO timestamp in the given
  // timezone, for the card date badge (which indexes the MONTHS array).
  function zonedDateParts(iso, tz) {
    var d = new Date(iso);
    try {
      var parts = new Intl.DateTimeFormat('en-US', tzOpts({ day: 'numeric', month: 'numeric' }, tz)).formatToParts(d);
      var find = function (type) {
        for (var i = 0; i < parts.length; i++) {
          if (parts[i].type === type) {
            return parseInt(parts[i].value, 10);
          }
        }
        return NaN;
      };
      var day = find('day');
      var month = find('month');
      if (!isNaN(day) && !isNaN(month)) {
        return { day: day, month: month - 1 };
      }
    } catch (e) {
      /* invalid timeZone — fall back to the viewer's local calendar */
    }
    return { day: d.getDate(), month: d.getMonth() };
  }

  function dateRange(startIso, endIso, tz) {
    if (!startIso) {
      return '';
    }
    var opts = { day: 'numeric', month: 'short', year: 'numeric' };
    var startStr = localeDate(startIso, opts, tz);
    if (!endIso) {
      return startStr;
    }
    var endStr = localeDate(endIso, opts, tz);
    return startStr === endStr ? startStr : startStr + ' – ' + endStr;
  }

  function dateTime(startIso, endIso, tz) {
    if (!startIso) {
      return '';
    }
    var dOpts = { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' };
    var tOpts = { hour: 'numeric', minute: '2-digit' };
    var str = localeDate(startIso, dOpts, tz) + ', ' + localeTime(startIso, tOpts, tz);
    if (endIso) {
      var endDate = localeDate(endIso, dOpts, tz);
      str += (endDate !== localeDate(startIso, dOpts, tz) ? ' - ' + endDate + ', ' : ' – ') + localeTime(endIso, tOpts, tz);
    }
    var label = zoneLabel(startIso, tz);
    if (label) {
      str += ' ' + label;
    }
    return str;
  }

  function typeLabel(venueType) {
    return TYPE_LABELS[venueType] || venueType || '';
  }

  // -- Loading skeletons ------------------------------------------------------

  function skeletonLine(width) {
    var line = el('div', 'agend-skel-line');
    line.style.width = width;
    return line;
  }

  function skeletonCard() {
    var card = el('article', 'agend-ev-card agend-ev-skeleton');
    card.setAttribute('aria-hidden', 'true');
    card.appendChild(el('div', 'agend-ev-card__media'));
    var body = el('div', 'agend-ev-card__body');
    body.appendChild(skeletonLine('40%'));
    body.appendChild(skeletonLine('85%'));
    body.appendChild(skeletonLine('60%'));
    body.appendChild(skeletonLine('75%'));
    card.appendChild(body);
    return card;
  }

  // One complete grid row of placeholders (3 when the layout is a single
  // column, i.e. list-like).
  function skeletonCount(cfg) {
    var cols = (cfg.layout && cfg.layout.desktop) || 3;
    return cols === 1 ? 3 : cols;
  }

  function appendGridSkeletons(grid, cfg) {
    for (var i = 0; i < skeletonCount(cfg); i++) {
      grid.appendChild(skeletonCard());
    }
  }

  function renderDetailSkeleton() {
    var wrap = el('div', 'agend-ev-detail agend-ev-skeleton agend-ev-detail-skeleton');
    wrap.setAttribute('role', 'status');
    var hidden = el('span', 'agend-visually-hidden', 'Loading event…');
    wrap.appendChild(hidden);
    wrap.setAttribute('aria-hidden', 'false');
    wrap.appendChild(el('div', 'agend-ev-detail__hero agend-skel-block'));
    var layout = el('div', 'agend-ev-detail__layout');
    var main = el('div', 'agend-ev-detail__main');
    ['30%', '95%', '90%', '80%', '60%'].forEach(function (w) {
      main.appendChild(skeletonLine(w));
    });
    layout.appendChild(main);
    var side = el('aside', 'agend-ev-detail__side');
    side.appendChild(el('div', 'agend-ev-detail__panel agend-skel-block'));
    side.appendChild(el('div', 'agend-ev-detail__panel agend-skel-block'));
    layout.appendChild(side);
    wrap.appendChild(layout);
    return wrap;
  }

  // -- Catalogue ------------------------------------------------------------

  function renderCard(event, cfg, onOpen) {
    var card = el('article', 'agend-ev-card');
    card.setAttribute('role', 'button');
    card.setAttribute('tabindex', '0');
    card.addEventListener('click', function () {
      onOpen(event.slug);
    });
    card.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' || e.key === ' ') {
        e.preventDefault();
        onOpen(event.slug);
      }
    });

    if (cfg.card.image) {
      var media = el('div', 'agend-ev-card__media');
      if (event.hero_image_url) {
        var img = el('img', 'agend-ev-card__img');
        img.src = event.hero_image_url;
        img.alt = event.name || '';
        img.loading = 'lazy';
        media.appendChild(img);
      } else {
        media.classList.add('agend-ev-card__media--placeholder');
      }
      if (cfg.card.dateBadge && event.start_date) {
        var parts = zonedDateParts(event.start_date, event.timezone);
        var badge = el('div', 'agend-ev-card__date-badge');
        badge.appendChild(el('span', 'agend-ev-card__date-month', MONTHS[parts.month]));
        badge.appendChild(el('span', 'agend-ev-card__date-day', parts.day));
        media.appendChild(badge);
      }
      if (event.sold_out) {
        media.appendChild(el('span', 'agend-ev-card__soldout', 'Sold Out'));
      }
      card.appendChild(media);
    }

    var body = el('div', 'agend-ev-card__body');

    if (cfg.card.pills) {
      var pills = el('div', 'agend-ev-card__pills');
      if (event.category && event.category.name) {
        pills.appendChild(el('span', 'agend-ev-pill agend-ev-pill--category', event.category.name));
      }
      var tl = typeLabel(event.venue_type);
      if (tl) {
        pills.appendChild(el('span', 'agend-ev-pill agend-ev-pill--type', tl));
      }
      if (event.member_only) {
        pills.appendChild(el('span', 'agend-ev-pill agend-ev-pill--members', 'Members only'));
      }
      body.appendChild(pills);
    }

    body.appendChild(el('h3', 'agend-ev-card__title', event.name || ''));

    var range = dateRange(event.start_date, event.end_date, event.timezone);
    if (range) {
      body.appendChild(el('div', 'agend-ev-card__date', range));
    }
    body.appendChild(el('div', 'agend-ev-card__location', event.venue_name || (event.venue_type === 'virtual' ? 'Online' : 'TBA')));

    if (cfg.card.description) {
      var desc = stripHtml(event.short_description || event.description || '');
      if (desc) {
        body.appendChild(el('p', 'agend-ev-card__desc', truncate(desc, cfg.card.excerptLength)));
      }
    }

    // Signed-in member registered for this event: show the state on the card
    // (list responses carry my_registration when a member bearer is present).
    if (event.my_registration) {
      body.appendChild(el('div', 'agend-ev-card__registered', '✓ Registered'));
    }

    if (cfg.card.pricing && event.price_summary) {
      var group = viewerGroup(event);
      // The applicable price is the member tier for a member/corporate viewer,
      // otherwise the non-member tier (which also covers an anonymous visitor —
      // the price they would pay). Consistent with the detail ticket list.
      var cardActiveIsMember = group === 'member' || group === 'corporate';
      var pricing = el('div', 'agend-ev-card__pricing');
      [
        ['Members', event.price_summary.member_from, cardActiveIsMember],
        ['Non-Members', event.price_summary.non_member_from, !cardActiveIsMember],
      ].forEach(function (pair) {
        var price = formatPrice(pair[1]);
        if (price === null) {
          return;
        }
        // The applicable price is conveyed by weight + highlight colour
        // (.is-yours), not a text suffix (SPEC-CORE-20260722 US-2.3).
        var row = el('div', 'agend-ev-price' + (pair[2] ? ' is-yours' : ''));
        row.appendChild(el('span', 'agend-ev-price__label', pair[0]));
        row.appendChild(el('span', 'agend-ev-price__value' + (price === 'FREE' ? ' is-free' : ''), price));
        pricing.appendChild(row);
      });
      body.appendChild(pricing);
    }

    card.appendChild(body);
    return card;
  }

  // -- Detail ---------------------------------------------------------------

  // Raw price for a pricing tier's group key (member_price / non_member_price /
  // corporate_price), or undefined when that group has no explicit price. Reads
  // the ticket's first pricing tier; a flat-priced ticket has no tiers.
  function ticketTierValue(entry, key) {
    var tiers = (entry && entry.pricingTiers) || [];
    if (!tiers.length) {
      return undefined;
    }
    var tier = tiers[0].tier || tiers[0];
    var v = tier[key];
    if (v === null || v === undefined) {
      return undefined;
    }
    return typeof v === 'string' ? parseFloat(v) : v;
  }

  function priceRow(label, price, isActive) {
    var row = el('div', 'agend-ev-price' + (isActive ? ' is-yours' : ''));
    row.appendChild(el('span', 'agend-ev-price__label', label));
    row.appendChild(el('span', 'agend-ev-price__value' + (price === 'FREE' ? ' is-free' : ''), price));
    return row;
  }

  // Builds the price rows for one ticket, highlighting the viewer's applicable
  // tier via .is-yours (SPEC-CORE-20260722 US-2.3). A flat-priced ticket (no
  // member/non-member split) shows a single highlighted price row.
  function ticketPriceRows(entry, group) {
    var container = el('div', 'agend-ev-detail__ticket-prices');
    var activeIsMember = group === 'member' || group === 'corporate';

    var memberVal = ticketTierValue(entry, 'member_price');
    var nonMemberVal = ticketTierValue(entry, 'non_member_price');

    if (memberVal === undefined && nonMemberVal === undefined) {
      var flat = formatPrice(ticketTierPrice(entry, group));
      if (flat !== null) {
        container.appendChild(priceRow('Price', flat, true));
      }
      return container;
    }

    var memberPrice = formatPrice(memberVal);
    if (memberPrice !== null) {
      container.appendChild(priceRow('Members', memberPrice, activeIsMember));
    }
    var nonMemberPrice = formatPrice(nonMemberVal);
    if (nonMemberPrice !== null) {
      container.appendChild(priceRow('Non-Members', nonMemberPrice, !activeIsMember));
    }
    return container;
  }

  function calendarLink(event) {
    var calendar = el('a', 'agend-ev-detail__calendar', 'Add to Calendar');
    calendar.href = restBase().replace(/\/$/, '') + '/events/' + encodeURIComponent(event.slug) + '/ical';
    return calendar;
  }

  function renderDetail(event, cfg, onBack, onRegister) {
    var wrap = el('div', 'agend-ev-detail');

    var back = el('button', 'agend-ev-detail__back', '← Back to Events');
    back.addEventListener('click', onBack);
    wrap.appendChild(back);

    var hero = el('div', 'agend-ev-detail__hero');
    if (event.hero_image_url) {
      hero.style.backgroundImage = 'linear-gradient(180deg, rgba(30,42,74,0.35), rgba(30,42,74,0.85)), url("' + event.hero_image_url + '")';
    }
    var heroInner = el('div', 'agend-ev-detail__hero-inner');
    var heroPills = el('div', 'agend-ev-card__pills');
    var cat = (event.categories && event.categories[0]) || event.category;
    if (cat && cat.name) {
      heroPills.appendChild(el('span', 'agend-ev-pill agend-ev-pill--category', cat.name));
    }
    var tl = typeLabel(event.venue_type);
    if (tl) {
      heroPills.appendChild(el('span', 'agend-ev-pill agend-ev-pill--type', tl));
    }
    if (event.member_only) {
      heroPills.appendChild(el('span', 'agend-ev-pill agend-ev-pill--members', 'Members only'));
    }
    heroInner.appendChild(heroPills);
    heroInner.appendChild(el('h2', 'agend-ev-detail__title', event.name || ''));
    heroInner.appendChild(el('div', 'agend-ev-detail__meta', [dateRange(event.start_date, event.end_date, event.timezone), event.venue_name || (event.venue_type === 'virtual' ? 'Online' : 'TBA')].filter(Boolean).join(' · ')));
    hero.appendChild(heroInner);
    wrap.appendChild(hero);

    var layout = el('div', 'agend-ev-detail__layout');
    var main = el('div', 'agend-ev-detail__main');

    if (event.description) {
      var about = el('section', 'agend-ev-detail__section');
      var aboutHeading = cfg.aboutHeading || {};
      if (aboutHeading.show !== false) {
        var aboutTitle = typeof aboutHeading.title === 'string' ? aboutHeading.title.trim() : '';
        about.appendChild(el('h3', 'agend-ev-detail__section-title', aboutTitle || 'About This Event'));
      }
      var para = el('div', 'agend-ev-detail__body-text');
      setSafeHtml(para, event.description);
      about.appendChild(para);
      main.appendChild(about);
    }

    if (event.speakers && event.speakers.length) {
      var presenters = el('section', 'agend-ev-detail__section');
      presenters.appendChild(el('h3', 'agend-ev-detail__section-title', 'Presenters'));
      event.speakers.forEach(function (speaker) {
        var presenter = el('div', 'agend-ev-detail__presenter');
        if (speaker.photo_url && /^https?:\/\//i.test(speaker.photo_url)) {
          var photo = el('img', 'agend-ev-detail__presenter-photo');
          photo.src = speaker.photo_url;
          photo.alt = speaker.name || '';
          photo.loading = 'lazy';
          presenter.appendChild(photo);
        }
        presenter.appendChild(el('h4', '', speaker.name || ''));
        if (speaker.title) {
          presenter.appendChild(el('p', '', speaker.title));
        }
        if (speaker.bio) {
          var bio = el('div', 'agend-ev-detail__body-text');
          setSafeHtml(bio, speaker.bio);
          presenter.appendChild(bio);
        }
        presenters.appendChild(presenter);
      });
      main.appendChild(presenters);
    }

    if (event.gallery_images && event.gallery_images.length) {
      var gallery = el('section', 'agend-ev-detail__section');
      gallery.appendChild(el('h3', 'agend-ev-detail__section-title', 'Gallery'));
      var images = el('div', 'agend-ev-detail__gallery');
      event.gallery_images.forEach(function (url) {
        if (!/^https?:\/\//i.test(url)) {
          return;
        }
        var image = el('img', '');
        image.src = url;
        image.alt = event.name || '';
        image.loading = 'lazy';
        images.appendChild(image);
      });
      gallery.appendChild(images);
      main.appendChild(gallery);
    }

    if (event.sponsors && event.sponsors.length) {
      var sponsors = el('section', 'agend-ev-detail__section');
      sponsors.appendChild(el('h3', 'agend-ev-detail__section-title', 'Sponsors'));
      var logos = el('div', 'agend-ev-detail__sponsors');
      event.sponsors.forEach(function (sp) {
        if (sp.logo_url) {
          var simg = el('img', 'agend-ev-detail__sponsor-logo');
          simg.src = sp.logo_url;
          simg.alt = sp.name || '';
          logos.appendChild(simg);
        } else {
          logos.appendChild(el('span', 'agend-ev-detail__sponsor-name', sp.name || ''));
        }
      });
      sponsors.appendChild(logos);
      main.appendChild(sponsors);
    }

    layout.appendChild(main);

    // Sidebar: registration panel + summary facts.
    var side = el('aside', 'agend-ev-detail__side');

    var reg = el('div', 'agend-ev-detail__panel agend-ev-detail__panel--register');
    reg.appendChild(el('h3', 'agend-ev-detail__panel-title', 'Registration'));

    // A members-only teaser has nothing to register for: the gateway withholds
    // its tickets, so the panel says who the event is for instead.
    if (isMemberOnlyTeaser(event)) {
      reg.appendChild(renderMemberOnlyNotice(event, cfg));
      reg.appendChild(calendarLink(event));
      side.appendChild(reg);
    } else {
      // Signed-in member already registered: show the state and offer additional
      // seats instead of the default CTA (SPEC-CORE-20260722 US-2.3).
      var isRegistered = !!event.my_registration;
      if (isRegistered) {
        reg.appendChild(el('div', 'agend-ev-detail__registered', '✓ You’re registered for this event'));
      }

      var ctaLabel = event.sold_out
        ? 'Sold Out'
        : (isRegistered ? 'Register Another Attendee' : 'Register Now');
      var registerBtn = el('button', 'agend-ev-detail__cta', ctaLabel);
      if (event.sold_out) {
        registerBtn.disabled = true;
      }
      registerBtn.setAttribute('data-agend-event-slug', event.slug);
      registerBtn.addEventListener('click', function () {
        if (!event.sold_out && typeof onRegister === 'function') {
          onRegister(event);
        }
      });
      reg.appendChild(registerBtn);
      reg.appendChild(calendarLink(event));
      var group = viewerGroup(event);
      if (group === 'member' || group === 'corporate') {
        reg.appendChild(el('p', 'agend-ev-detail__note', 'Your member or organisation rate is shown where available. Final pricing is confirmed at checkout.'));
      } else {
        reg.appendChild(el('p', 'agend-ev-detail__note', 'The non-member rate is shown where available. Final pricing is confirmed at checkout.'));
      }
      side.appendChild(reg);

      // Tickets panel: all ticket types with the viewer's applicable price
      // highlighted (SPEC-CORE-20260722 US-2.3). Fetched async; removed if the
      // event has no purchasable tickets or the fetch fails.
      var ticketsPanel = el('div', 'agend-ev-detail__panel agend-ev-detail__panel--tickets');
      ticketsPanel.appendChild(el('h3', 'agend-ev-detail__panel-title', 'Tickets'));
      var ticketsBody = el('div', 'agend-ev-detail__tickets');
      ticketsBody.appendChild(el('div', 'agend-ev-status', 'Loading tickets…'));
      ticketsPanel.appendChild(ticketsBody);
      side.appendChild(ticketsPanel);

      apiGet('/events/' + encodeURIComponent(event.slug) + '/tickets', {}).then(function (body) {
        var items = unwrapList(body).items;
        if (!items.length) {
          if (ticketsPanel.parentNode) {
            ticketsPanel.parentNode.removeChild(ticketsPanel);
          }
          return;
        }
        ticketsBody.innerHTML = '';
        items.forEach(function (entry) {
          var ticket = entry.ticket || entry;
          var block = el('div', 'agend-ev-detail__ticket');
          block.appendChild(el('span', 'agend-ev-detail__ticket-name', ticket.name || 'Ticket'));
          block.appendChild(ticketPriceRows(entry, group));
          // The same for every viewer, as the server-rendered panel must be
          // (its HTML can sit in a shared object cache); the registration view
          // says what the restriction means for this viewer.
          if (ticketAudience(entry)) {
            block.appendChild(audienceNote(entry, 'label'));
          }
          ticketsBody.appendChild(block);
        });
      }).catch(function () {
        if (ticketsPanel.parentNode) {
          ticketsPanel.parentNode.removeChild(ticketsPanel);
        }
      });
    }

    var facts = el('div', 'agend-ev-detail__panel');
    facts.appendChild(el('h3', 'agend-ev-detail__panel-title', 'Details'));
    [
      ['Date & Time', dateTime(event.start_date, event.end_date, event.timezone)],
      ['Location', [event.venue_name, event.venue_address, event.venue_city].filter(Boolean).join(', ') || (event.venue_type === 'virtual' ? 'Online' : 'TBA')],
      ['Format', tl],
    ].forEach(function (pair) {
      if (!pair[1]) {
        return;
      }
      var row = el('div', 'agend-ev-detail__fact');
      row.appendChild(el('span', 'agend-ev-detail__fact-label', pair[0]));
      row.appendChild(el('span', 'agend-ev-detail__fact-value', pair[1]));
      facts.appendChild(row);
    });
    side.appendChild(facts);

    layout.appendChild(side);
    wrap.appendChild(layout);
    return wrap;
  }

  function renderNotFound(onBack) {
    var wrap = el('div', 'agend-ev-detail');
    var back = el('button', 'agend-ev-detail__back', '← Back to Events');
    back.addEventListener('click', onBack);
    wrap.appendChild(back);
    var msg = el('div', 'agend-ev-status', 'Event not found.');
    wrap.appendChild(msg);
    return wrap;
  }

  // -- Filter bar + pagination ---------------------------------------------

  // Opens/closes a popover panel anchored to a toggle. The panel is
  // position:fixed and positioned from the toggle's viewport rect, so it is
  // never clipped by an ancestor's overflow (e.g. an Elementor section with
  // overflow:hidden) even when the results grid is short. Caps its height to
  // the space below the toggle so a long list scrolls inside the panel. Handles
  // outside click, Escape, and reposition on scroll/resize.
  function attachPopover(toggle, panel) {
    var isOpen = false;
    var themed = false;

    var position = function () {
      var rect = toggle.getBoundingClientRect();
      panel.style.top = Math.round(rect.bottom + 4) + 'px';
      panel.style.left = Math.round(rect.left) + 'px';
      panel.style.minWidth = Math.round(rect.width) + 'px';
      var available = window.innerHeight - rect.bottom - 16;
      panel.style.maxHeight = Math.max(160, available) + 'px';
    };

    var reposition = function () {
      if (isOpen) {
        position();
      }
    };

    var close = function () {
      if (!isOpen) {
        return;
      }
      isOpen = false;
      panel.hidden = true;
      toggle.setAttribute('aria-expanded', 'false');
      window.removeEventListener('scroll', reposition, true);
      window.removeEventListener('resize', reposition);
    };

    var open = function () {
      // Portal to <body> so the panel escapes any ancestor stacking context
      // (Elementor sections use position:relative;z-index:1, which traps a
      // fixed child so later sections paint over it) and any ancestor overflow.
      // Copy the widget's theme custom properties over on first open so styling
      // survives the move out of the widget subtree.
      if (panel.parentNode !== document.body) {
        if (!themed) {
          var root = toggle.closest('.agend-events-catalogue');
          if (root) {
            [
              '--agend-ev-heading',
              '--agend-ev-body',
              '--agend-ev-accent',
              '--agend-ev-button',
              '--agend-ev-button-text',
              '--agend-ev-card-radius',
            ].forEach(function (name) {
              var val = getComputedStyle(root).getPropertyValue(name);
              if (val) {
                panel.style.setProperty(name, val.trim());
              }
            });
          }
          themed = true;
        }
        document.body.appendChild(panel);
      }
      isOpen = true;
      panel.hidden = false;
      toggle.setAttribute('aria-expanded', 'true');
      position();
      window.addEventListener('scroll', reposition, true);
      window.addEventListener('resize', reposition);
    };

    toggle.addEventListener('click', function (e) {
      e.stopPropagation();
      if (isOpen) {
        close();
      } else {
        open();
      }
    });
    panel.addEventListener('click', function (e) {
      e.stopPropagation();
    });
    document.addEventListener('click', close);
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        close();
      }
    });

    return { close: close };
  }

  // A checkbox dropdown filter (US-2.5). Renders a toggle button and a panel of
  // checkboxes; onChange(values[]) fires whenever a checkbox is toggled. Options
  // are added via the returned addOption (categories/cities load asynchronously).
  function buildCheckboxFilter(allLabel, onChange) {
    var wrap = el('div', 'agend-ev-multiselect');
    var toggle = el('button', 'agend-ev-filter agend-ev-multiselect__toggle', allLabel);
    toggle.type = 'button';
    toggle.setAttribute('aria-expanded', 'false');
    var panel = el('div', 'agend-ev-multiselect__panel');
    panel.hidden = true;
    var selected = [];

    var updateLabel = function () {
      if (!selected.length) {
        toggle.textContent = allLabel;
      } else if (selected.length === 1) {
        toggle.textContent = selected[0].label;
      } else {
        toggle.textContent = selected.length + ' selected';
      }
    };

    var addOption = function (value, label) {
      var row = el('label', 'agend-ev-multiselect__option');
      var cb = el('input', 'agend-ev-multiselect__checkbox');
      cb.type = 'checkbox';
      cb.value = value;
      cb.addEventListener('change', function () {
        if (cb.checked) {
          selected.push({ value: value, label: label });
        } else {
          selected = selected.filter(function (s) {
            return s.value !== value;
          });
        }
        updateLabel();
        onChange(
          selected.map(function (s) {
            return s.value;
          }),
        );
      });
      row.appendChild(cb);
      row.appendChild(el('span', 'agend-ev-multiselect__optlabel', label));
      panel.appendChild(row);
    };

    attachPopover(toggle, panel);

    wrap.appendChild(toggle);
    wrap.appendChild(panel);
    return { wrap: wrap, addOption: addOption };
  }

  // The most pages of in-scope events read to build the City options, at the
  // gateway's largest page size: the first 1000 events. This bounds the
  // requests one catalogue makes; a city first seen beyond them is not offered.
  var MAX_CITY_SCOPE_PAGES = 10;
  var CITY_SCOPE_PAGE_SIZE = 100;

  // The Agend Filter registry's source for the event City filter
  // (includes/records/filters.php).
  var CITY_FILTER_SOURCE = '/events/venues';

  // The catalogue's fixed scope: its timeframe and the editor's exclusions,
  // without any visitor filter. reloadCatalogue() sends the same values.
  function catalogueScope(cfg) {
    var exclusions = cfg.exclusions || {};
    return {
      timeframe: cfg.timeframe || 'upcoming',
      excludeCategories: exclusions.categories || [],
      excludeVenueTypes: exclusions.venueTypes || [],
      excludeCities: exclusions.cities || [],
      excludeCategoriesMatch: exclusions.categoryMatch || 'any',
    };
  }

  // Groups the venue cities of a list of events, ignoring case and surrounding
  // spaces. Each option is labelled with the first spelling seen and keeps
  // every raw spelling, because the gateway's `cities` filter matches exactly.
  function cityOptionsFromEvents(events) {
    var byKey = Object.create(null);
    var options = [];
    (events || []).forEach(function (event) {
      var raw = event && typeof event.venue_city === 'string' ? event.venue_city : '';
      var label = raw.trim();
      if (!label) {
        return;
      }
      var key = label.toLowerCase();
      var option = byKey[key];
      if (!option) {
        option = byKey[key] = { label: label, values: [] };
        options.push(option);
      }
      if (option.values.indexOf(raw) === -1) {
        option.values.push(raw);
      }
    });
    return options.sort(function (a, b) {
      return a.label.localeCompare(b.label, undefined, { sensitivity: 'base' });
    });
  }

  // The City options for a catalogue: the cities of the events it can show
  // (its timeframe and exclusions applied), so every option matches at least
  // one event. The saved venues list is not used: it holds venues no event in
  // scope uses and misses one-off event venues.
  function loadScopeCities(cfg) {
    var scope = catalogueScope(cfg);
    var fetchPage = function (page) {
      var query = { page: page, perPage: CITY_SCOPE_PAGE_SIZE };
      Object.keys(scope).forEach(function (key) {
        query[key] = scope[key];
      });
      return apiGet('/events', query).then(unwrapList);
    };
    return fetchPage(1)
      .then(function (first) {
        var pages = Math.min((first.pagination && first.pagination.total_pages) || 1, MAX_CITY_SCOPE_PAGES);
        var rest = [];
        for (var page = 2; page <= pages; page++) {
          rest.push(
            fetchPage(page).catch(function () {
              return { items: [] };
            }),
          );
        }
        return Promise.all(rest).then(function (more) {
          var events = more.reduce(function (all, result) {
            return all.concat(result.items);
          }, first.items);
          return cityOptionsFromEvents(events);
        });
      })
      .catch(function () {
        return [];
      });
  }

  function buildFilterBar(root, cfg, state, reload) {
    if (!cfg.filters.search && !cfg.filters.category && !cfg.filters.type && !cfg.filters.city && !cfg.filters.date) {
      return;
    }
    var bar = el('div', 'agend-ev-filterbar');

    if (cfg.filters.search) {
      var search = el('input', 'agend-ev-search');
      search.type = 'search';
      search.placeholder = 'Search events…';
      var debounce;
      search.addEventListener('input', function () {
        window.clearTimeout(debounce);
        debounce = window.setTimeout(function () {
          state.search = search.value.trim();
          state.page = 1;
          reload();
        }, 300);
      });
      bar.appendChild(search);
    }

    // Excluded categories can never match an event in this widget, so offering
    // them in the filter would only produce empty results.
    var excludedCategories = (cfg.exclusions && cfg.exclusions.categories) || [];

    if (cfg.filters.category) {
      if (cfg.filters.categoryMulti) {
        var catMulti = buildCheckboxFilter('All Categories', function (values) {
          state.categories = values;
          state.category = '';
          state.page = 1;
          reload();
        });
        apiGet('/events/categories', {}).then(function (body) {
          unwrapList(body).items.forEach(function (cat) {
            if (excludedCategories.indexOf(String(cat.id)) !== -1) {
              return;
            }
            catMulti.addOption(String(cat.id), cat.name);
          });
        });
        bar.appendChild(catMulti.wrap);
      } else {
        var category = el('select', 'agend-ev-filter');
        category.appendChild(new Option('All Categories', ''));
        apiGet('/events/categories', {}).then(function (body) {
          unwrapList(body).items.forEach(function (cat) {
            if (excludedCategories.indexOf(String(cat.id)) !== -1) {
              return;
            }
            category.appendChild(new Option(cat.name, cat.id));
          });
        });
        category.addEventListener('change', function () {
          state.category = category.value;
          state.page = 1;
          reload();
        });
        bar.appendChild(category);
      }
    }

    if (cfg.filters.type) {
      var typeOptions = [
        ['physical', 'In-Person'],
        ['virtual', 'Online'],
        ['hybrid', 'Hybrid'],
      ];
      if (cfg.filters.typeMulti) {
        var typeMulti = buildCheckboxFilter('All Types', function (values) {
          state.types = values;
          state.type = '';
          state.page = 1;
          reload();
        });
        typeOptions.forEach(function (o) {
          typeMulti.addOption(o[0], o[1]);
        });
        bar.appendChild(typeMulti.wrap);
      } else {
        var type = el('select', 'agend-ev-filter');
        type.appendChild(new Option('All Types', ''));
        typeOptions.forEach(function (o) {
          type.appendChild(new Option(o[1], o[0]));
        });
        type.addEventListener('change', function () {
          state.type = type.value;
          state.page = 1;
          reload();
        });
        bar.appendChild(type);
      }
    }

    if (cfg.filters.city) {
      // Both controls filter with `cities`, the exact match, on every raw
      // spelling an option stands for.
      var citySpellings = Object.create(null);
      var cityLoad = loadScopeCities(cfg).then(function (options) {
        options.forEach(function (option) {
          citySpellings[option.label] = option.values;
        });
        return options;
      });
      var citiesFor = function (labels) {
        return labels.reduce(function (all, label) {
          return all.concat(citySpellings[label] || [label]);
        }, []);
      };
      if (cfg.filters.cityMulti) {
        var cityMulti = buildCheckboxFilter('All Cities', function (values) {
          state.cities = citiesFor(values);
          state.city = '';
          state.page = 1;
          reload();
        });
        cityLoad.then(function (options) {
          options.forEach(function (option) {
            cityMulti.addOption(option.label, option.label);
          });
        });
        bar.appendChild(cityMulti.wrap);
      } else {
        var city = el('select', 'agend-ev-filter');
        city.appendChild(new Option('All Cities', ''));
        cityLoad.then(function (options) {
          options.forEach(function (option) {
            city.appendChild(new Option(option.label, option.label));
          });
        });
        city.addEventListener('change', function () {
          state.cities = city.value ? citiesFor([city.value]) : [];
          state.city = '';
          state.page = 1;
          reload();
        });
        bar.appendChild(city);
      }
    }

    // Date range dropdown (US-2.4): two date fields filtering on event start
    // date. "Starting after" sets a lower bound, "starting before" an upper
    // bound; both together select events starting between the two dates.
    if (cfg.filters.date) {
      var dateWrap = el('div', 'agend-ev-datefilter');
      var dateToggle = el('button', 'agend-ev-filter agend-ev-datefilter__toggle', 'All Dates');
      dateToggle.type = 'button';
      dateToggle.setAttribute('aria-expanded', 'false');

      var panel = el('div', 'agend-ev-datefilter__panel');
      panel.hidden = true;

      var afterField = el('label', 'agend-ev-datefilter__field');
      afterField.appendChild(el('span', 'agend-ev-datefilter__label', 'Starting after'));
      var afterInput = el('input', 'agend-ev-datefilter__input');
      afterInput.type = 'date';
      afterField.appendChild(afterInput);

      var beforeField = el('label', 'agend-ev-datefilter__field');
      beforeField.appendChild(el('span', 'agend-ev-datefilter__label', 'Starting before'));
      var beforeInput = el('input', 'agend-ev-datefilter__input');
      beforeInput.type = 'date';
      beforeField.appendChild(beforeInput);

      var clearBtn = el('button', 'agend-ev-datefilter__clear', 'Clear');
      clearBtn.type = 'button';

      panel.appendChild(afterField);
      panel.appendChild(beforeField);
      panel.appendChild(clearBtn);

      // DD/MM/YYYY for the toggle label (tenant-facing date format).
      var fmtDate = function (d) {
        var parts = d.split('-');
        return parts.length === 3 ? parts[2] + '/' + parts[1] + '/' + parts[0] : d;
      };
      var updateLabel = function () {
        var a = afterInput.value;
        var b = beforeInput.value;
        if (a && b) {
          dateToggle.textContent = fmtDate(a) + ' – ' + fmtDate(b);
        } else if (a) {
          dateToggle.textContent = 'After ' + fmtDate(a);
        } else if (b) {
          dateToggle.textContent = 'Before ' + fmtDate(b);
        } else {
          dateToggle.textContent = 'All Dates';
        }
      };
      var applyDates = function () {
        // Inclusive of both selected days: after = start of day, before = end
        // of day, so the range brackets whole days.
        state.startAfter = afterInput.value ? afterInput.value + 'T00:00:00' : '';
        state.startBefore = beforeInput.value ? beforeInput.value + 'T23:59:59' : '';
        state.page = 1;
        updateLabel();
        reload();
      };

      afterInput.addEventListener('change', applyDates);
      beforeInput.addEventListener('change', applyDates);
      clearBtn.addEventListener('click', function () {
        afterInput.value = '';
        beforeInput.value = '';
        applyDates();
      });

      attachPopover(dateToggle, panel);

      dateWrap.appendChild(dateToggle);
      dateWrap.appendChild(panel);
      bar.appendChild(dateWrap);
    }

    root.appendChild(bar);
  }

  function renderPagination(root, cfg, state, pagination, reload) {
    if (cfg.pagination.style === 'none' || !pagination) {
      return;
    }
    var nav = el('div', 'agend-ev-pagination');
    if (cfg.pagination.style === 'load_more') {
      if (pagination.has_next) {
        var more = el('button', 'agend-ev-loadmore', 'Load more events');
        more.addEventListener('click', function () {
          state.page = (pagination.page || state.page) + 1;
          state.append = true;
          reload();
        });
        nav.appendChild(more);
      }
    } else {
      for (var i = 1; i <= (pagination.total_pages || 1); i++) {
        (function (pageNum) {
          var btn = el('button', 'agend-ev-page' + (pageNum === pagination.page ? ' is-active' : ''), pageNum);
          btn.addEventListener('click', function () {
            state.page = pageNum;
            reload();
          });
          nav.appendChild(btn);
        })(i);
      }
    }
    root.appendChild(nav);
  }

  // -- Registration + payment ----------------------------------------------

  // Ticket price for the viewer's price group. Anonymous visitors resolve to
  // non-member pricing; a signed-in member's group arrives server-resolved on
  // the event payload as `viewer_price_group` (SPEC-CORE-20260722 US-2.1) and
  // the gateway re-resolves it at registration time, so this is display-only.
  function ticketTierPrice(entry, group) {
    var tiers = (entry && entry.pricingTiers) || [];
    if (tiers.length) {
      var tier = tiers[0].tier || tiers[0];
      var v;
      if (group === 'corporate') {
        v = tier.corporate_price != null ? tier.corporate_price : tier.member_price;
      } else if (group === 'member') {
        v = tier.member_price;
      } else {
        v = tier.non_member_price;
      }
      if (v === null || v === undefined) {
        v = tier.non_member_price != null ? tier.non_member_price : tier.member_price;
      }
      return typeof v === 'string' ? parseFloat(v) : (v || 0);
    }
    var t = (entry && entry.ticket) || entry || {};
    var p = t.price != null ? t.price : t.base_price;
    return typeof p === 'string' ? parseFloat(p) : (p || 0);
  }

  // The viewer's server-resolved price group, or '' when signed out. Presence
  // of the enrichment field is the signed-in signal (no extra probe request).
  function viewerGroup(event) {
    return (event && event.viewer_price_group) || '';
  }

  function labelledField(labelText, input) {
    var wrap = el('label', 'agend-ev-reg__field');
    wrap.appendChild(el('span', 'agend-ev-reg__field-label', labelText));
    wrap.appendChild(input);
    return wrap;
  }

  function textInput(type, placeholder) {
    var input = el('input', 'agend-ev-reg__input');
    input.type = type || 'text';
    if (placeholder) {
      input.placeholder = placeholder;
    }
    return input;
  }

  function checkoutSignInState(slug) {
    var current = new URL(window.location.href);
    if (current.searchParams.get('agend_resume_booking') !== slug) return null;
    try {
      var saved = JSON.parse(sessionStorage.getItem('agend_event_checkout_selection'));
      if (saved && saved.target === current.href && saved.expires > Date.now()) return saved;
    } catch (error) {
      // Ticket selection works even when storage is unavailable.
    }
    return null;
  }

  function checkoutSignInDestination(cfg) {
    if (!cfg.checkoutSignInUrl) return null;
    var destination;
    try {
      destination = new URL(cfg.checkoutSignInUrl, window.location.href);
    } catch (error) {
      return null;
    }
    if (destination.origin !== window.location.origin || destination.username || destination.password) return null;
    destination.searchParams.set('agend_event_signin', '1');
    return destination;
  }

  // Sends the visitor to the checkout sign-in page, remembering this event
  // (and any ticket quantities already chosen) so they come back to book it.
  function signInAndResume(link, slug, lines) {
    link.addEventListener('click', function (event) {
      var target = new URL(window.location.href);
      target.searchParams.set('agend_resume_booking', slug);
      // A WordPress login destination returns through redirect_to, so point it
      // back at this event with the resume flag.
      var destination = new URL(link.href, window.location.href);
      if (destination.searchParams.has('redirect_to')) {
        destination.searchParams.set('redirect_to', target.href);
        link.href = destination.href;
      }
      var quantities = Object.keys(lines).reduce(function (selected, id) {
        if (lines[id].qty > 0) selected[id] = lines[id].qty;
        return selected;
      }, {});
      try {
        sessionStorage.setItem('agend_event_checkout_selection', JSON.stringify({
          target: target.href,
          expires: Date.now() + 30 * 60 * 1000,
          quantities: quantities,
        }));
      } catch (error) {
        // Restricted storage still permits sign-in.
      }
      event.preventDefault();
      window.location.assign(link.href);
    });
  }

  function eventCheckoutSignIn(cfg, slug, lines) {
    var destination = checkoutSignInDestination(cfg);
    if (!destination) return null;
    var link = el('a', 'agend-ev-reg__signin', 'Sign in for member pricing');
    link.href = destination.href;
    signInAndResume(link, slug, lines);
    return link;
  }

  // -- Members-only events --------------------------------------------------

  // A members-only event reaches a viewer who is not an entitled member as a
  // teaser: its protected details are withheld and the gateway refuses its
  // tickets, so there is nothing to register for.
  function isMemberOnlyTeaser(event) {
    return !!(event && event.teaser && event.teaser.access === 'member_only');
  }

  // Whether the viewer is signed in the way this site's member sign-in mode
  // needs. In `credentials` mode only a stored member session reaches the
  // gateway as a member; a WordPress login alone does not.
  function memberSignedIn() {
    var page = window.agendApps || {};
    if (page.memberAuthMode === 'credentials') {
      return page.loggedIn === true;
    }
    return page.signedIn === true || page.loggedIn === true;
  }

  // From the registration view, `lines` carries the chosen quantities, and the
  // visitor comes back to the registration view with them, through the
  // WordPress login as well as the checkout sign-in page.
  function memberOnlySignInLink(cfg, slug, lines) {
    var link = el('a', 'agend-ev-detail__cta agend-ev-members-only__cta', 'Sign in to register');
    var destination = checkoutSignInDestination(cfg);
    if (destination) {
      link.href = destination.href;
      signInAndResume(link, slug, lines || {});
      return link;
    }
    var login;
    try {
      login = new URL(cfg.loginUrl || '/wp-login.php', window.location.href);
      var back = new URL(window.location.href);
      if (lines) {
        back.searchParams.set('agend_resume_booking', slug);
      }
      login.searchParams.set('redirect_to', back.href);
    } catch (error) {
      return link;
    }
    link.href = login.href;
    if (lines) {
      signInAndResume(link, slug, lines);
    }
    return link;
  }

  function renderMemberOnlyNotice(event, cfg) {
    var notice = el('div', 'agend-ev-members-only');
    if (memberSignedIn()) {
      notice.appendChild(el('p', 'agend-ev-members-only__text', 'This event is for members. We couldn’t find a current membership for your account, so registration isn’t available.'));
      return notice;
    }
    notice.appendChild(el('p', 'agend-ev-members-only__text', 'This event is for members. Sign in to see the full details and register.'));
    notice.appendChild(memberOnlySignInLink(cfg, event.slug));
    return notice;
  }

  // -- Audience-restricted tickets ------------------------------------------

  // A ticket restricted to a group carries `audience: { label, eligible }`.
  // `eligible` is true or false only when the gateway knew who was asking; null,
  // or a gateway that does not send it yet, means unknown. Unknown is never
  // read as eligible or as not eligible.
  function ticketAudience(entry) {
    var audience = entry && entry.audience;
    if (!audience || typeof audience !== 'object') {
      return null;
    }
    return {
      label: typeof audience.label === 'string' ? audience.label.trim().replace(/\.+$/, '') : '',
      eligible: audience.eligible === true ? true : (audience.eligible === false ? false : null),
    };
  }

  // open: unrestricted. eligible: the viewer is in the audience. locked: the
  // viewer is known not to be. signin: unknown and signed out, which the gateway
  // always refuses. unknown: signed in, but the gateway did not say.
  function ticketAccess(entry) {
    var audience = ticketAudience(entry);
    if (!audience) {
      return 'open';
    }
    if (audience.eligible === true) {
      return 'eligible';
    }
    if (audience.eligible === false) {
      return 'locked';
    }
    return memberSignedIn() ? 'unknown' : 'signin';
  }

  function ticketBuyable(access) {
    return access !== 'locked' && access !== 'signin';
  }

  var AUDIENCE_REASONS = {
    locked: 'You are not eligible for this ticket yet.',
    signin: 'Sign in with an eligible account to buy this ticket.',
  };

  // A member who is not eligible yet may become eligible while the registration
  // view is open, so the view reads the tickets again this often, this many
  // times at most.
  var ELIGIBILITY_RECHECK_MS = 5000;
  var ELIGIBILITY_RECHECK_LIMIT = 12;

  function audienceNote(entry, access) {
    var audience = ticketAudience(entry);
    var note = el('p', 'agend-ev-audience agend-ev-audience--' + access);
    note.appendChild(el('span', 'agend-ev-audience__label', audience.label || 'Restricted ticket'));
    if (AUDIENCE_REASONS[access]) {
      note.appendChild(document.createTextNode('. ' + AUDIENCE_REASONS[access]));
    }
    return note;
  }

  // The ticket's own description, where the organisation explains how to
  // become eligible. Rich text goes through the same DOMPurify pass as event
  // descriptions (and becomes plain text without it); plain text is set as
  // text. Either way its bare web addresses are then linked.
  //
  // A line reading `[when eligible]` splits the description in two. The text
  // before it is for a viewer the gateway has not said is eligible; the text
  // after it replaces that for a viewer it has. The marker line is never shown.
  var ELIGIBLE_MARKER = '[when eligible]';

  function isEligibleMarker(line) {
    return line.trim().toLowerCase() === ELIGIBLE_MARKER;
  }

  function ticketDescriptionText(entry) {
    var ticket = entry && entry.ticket;
    var text = ticket && typeof ticket.description === 'string' ? ticket.description : '';
    var lines = text.split(/\r\n|\r|\n/);
    var at = -1;
    for (var i = 0; i < lines.length && at === -1; i += 1) {
      if (isEligibleMarker(lines[i])) at = i;
    }
    if (at === -1) {
      return text.trim();
    }
    var audience = ticketAudience(entry);
    var part = audience && audience.eligible === true
      ? lines.slice(at + 1).filter(function (line) { return !isEligibleMarker(line); })
      : lines.slice(0, at);
    return part.join('\n').trim();
  }

  function ticketDescription(entry) {
    var text = ticketDescriptionText(entry);
    if (!text) {
      return null;
    }
    var node = el('div', 'agend-ev-reg__ticket-desc');
    if (/<[a-z][^>]*>/i.test(text)) {
      setSafeHtml(node, text);
    } else {
      node.textContent = text;
    }
    linkWebAddresses(node);
    return node;
  }

  // Drops sentence punctuation from the end of a matched address in one
  // backwards pass. A closing `)` or `]` stays when it balances an opening one
  // inside the address, as in `.../Test_(medicine)`.
  function trimWebAddress(raw) {
    var unmatched = { ')': 0, ']': 0 };
    for (var i = 0; i < raw.length; i += 1) {
      var ch = raw.charAt(i);
      if (ch === '(') unmatched[')'] -= 1;
      else if (ch === '[') unmatched[']'] -= 1;
      else if (ch === ')' || ch === ']') unmatched[ch] += 1;
    }
    var end = raw.length;
    while (end > 0) {
      var last = raw.charAt(end - 1);
      if ('.,;:!?'.indexOf(last) !== -1) {
        end -= 1;
      } else if ((last === ')' || last === ']') && unmatched[last] > 0) {
        unmatched[last] -= 1;
        end -= 1;
      } else {
        break;
      }
    }
    return raw.slice(0, end);
  }

  // Wraps each bare http(s) address in a text node in a link, leaving text
  // already inside a link alone. Builds nodes, never markup.
  function linkWebAddresses(root) {
    var walker = document.createTreeWalker(root, window.NodeFilter.SHOW_TEXT, null);
    var textNodes = [];
    while (walker.nextNode()) {
      if (!(walker.currentNode.parentNode && walker.currentNode.parentNode.closest && walker.currentNode.parentNode.closest('a'))) {
        textNodes.push(walker.currentNode);
      }
    }
    textNodes.forEach(function (textNode) {
      var text = textNode.nodeValue;
      var pattern = /https?:\/\/[^\s<>"']+/g;
      var parts = document.createDocumentFragment();
      var last = 0;
      var match;
      while ((match = pattern.exec(text)) !== null) {
        var url = trimWebAddress(match[0]);
        parts.appendChild(document.createTextNode(text.slice(last, match.index)));
        var link = el('a', 'agend-ev-reg__ticket-link', url);
        link.href = url;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        parts.appendChild(link);
        last = match.index + url.length;
        pattern.lastIndex = last;
      }
      if (last === 0) {
        return;
      }
      parts.appendChild(document.createTextNode(text.slice(last)));
      textNode.parentNode.replaceChild(parts, textNode);
    });
  }

  // The gateway's error from a proxied response: the WordPress proxy wraps it
  // as data.body.error, the gateway itself as error.
  // The cart refuses with details.reason `audience_restricted`; registration
  // refuses with the code AUDIENCE_RESTRICTED.
  function isAudienceRefusal(error) {
    return !!error && ((error.details && error.details.reason === 'audience_restricted') || error.code === 'AUDIENCE_RESTRICTED');
  }

  function audienceRefusalMessage(entry) {
    var ticket = (entry && entry.ticket) || {};
    var audience = ticketAudience(entry);
    var name = ticket.name || 'this ticket';
    var forWhom = audience && audience.label ? ' (' + audience.label + ')' : '';
    var message = memberSignedIn()
      ? 'Your account is not eligible for ' + name + ' yet' + forWhom + '.'
      : name + ' is only for eligible accounts' + forWhom + '. Sign in with an eligible account to buy it.';
    if (audience && ticketDescriptionText(entry)) {
      // Every restricted ticket shows its description, so this points at
      // something on screen.
      message += ' The ticket description explains how to become eligible.';
    }
    return message;
  }

  // Registration screen (US-EVT.9): ticket quantity selection, per-seat
  // attendee details, guest buyer capture, order summary, then register +
  // (for paid tickets) hand off to the checkout session (US-EVT.10).
  function renderRegistration(event, cfg, onBack, onSuccess) {
    var wrap = el('div', 'agend-ev-reg');

    var back = el('button', 'agend-ev-detail__back', '← Back to Event');
    back.addEventListener('click', onBack);
    wrap.appendChild(back);

    wrap.appendChild(el('h2', 'agend-ev-reg__title', 'Register: ' + (event.name || '')));
    wrap.appendChild(el('div', 'agend-ev-reg__meta', dateRange(event.start_date, event.end_date, event.timezone)));

    if (isMemberOnlyTeaser(event)) {
      wrap.appendChild(renderMemberOnlyNotice(event, cfg));
      return wrap;
    }

    var status = el('div', 'agend-ev-status', 'Loading tickets…');
    wrap.appendChild(status);

    var form = el('div', 'agend-ev-reg__form');
    form.style.display = 'none';
    wrap.appendChild(form);

    var ticketsSection = el('div', 'agend-ev-reg__tickets');
    form.appendChild(ticketsSection);
    if (cfg.cartEnabled) {
      form.insertBefore(el('p', 'agend-ev-reg__attendee-note', 'Leave attendee details blank to assign a ticket to the buyer.'), ticketsSection);
    }

    // Signed-in member: identity and price group are resolved server-side
    // from the bearer (SPEC-CORE-20260722 US-2.3), so lines are priced at the
    // member's rate and the guest buyer capture is skipped.
    var group = viewerGroup(event) || 'non_member';
    var isSignedIn = !!viewerGroup(event);
    var rateMessage = group === 'member' || group === 'corporate'
      ? 'Your member or organisation rate is shown where available. Final pricing is confirmed at checkout.'
      : 'The non-member rate is shown where available. Final pricing is confirmed at checkout.';
    var rateNote = el('p', 'agend-ev-reg__rate-note', rateMessage);
    form.insertBefore(rateNote, ticketsSection);

    // Buyer (guest) details.
    var buyerSection = el('div', 'agend-ev-reg__section');
    buyerSection.appendChild(el('h3', 'agend-ev-reg__section-title', 'Your Details'));
    var buyerFirst = textInput('text', 'First name');
    var buyerLast = textInput('text', 'Last name');
    var buyerEmail = textInput('email', 'you@example.com');
    var buyerPhone = textInput('tel', 'Phone (optional)');
    var buyerGrid = el('div', 'agend-ev-reg__grid');
    buyerGrid.appendChild(labelledField('First name', buyerFirst));
    buyerGrid.appendChild(labelledField('Last name', buyerLast));
    buyerGrid.appendChild(labelledField('Email', buyerEmail));
    buyerGrid.appendChild(labelledField('Phone', buyerPhone));
    buyerSection.appendChild(buyerGrid);
    if (isSignedIn || cfg.cartEnabled) {
      buyerSection.style.display = 'none';
    }
    form.appendChild(buyerSection);

    var summary = el('div', 'agend-ev-reg__summary');
    form.appendChild(summary);

    var errorBox = el('div', 'agend-ev-reg__error');
    errorBox.setAttribute('role', 'alert');
    errorBox.style.display = 'none';
    form.appendChild(errorBox);

    var submit = el('button', 'agend-ev-detail__cta agend-ev-reg__submit', cfg.cartEnabled ? 'Add to Cart' : 'Confirm Registration');
    form.appendChild(submit);

    // ticketId -> { entry, qty, price, attendeeRows: [{firstName,lastName,email,answers}], questionControls }
    var lines = {};
    var attendeeFields = [];
    var resume = checkoutSignInState(event.slug);
    var signIn = !isSignedIn && (cfg.onDetailPage || cfg.ssrDetail)
      ? eventCheckoutSignIn(cfg, event.slug, lines) : null;

    function total() {
      return Object.keys(lines).reduce(function (sum, id) {
        return sum + lines[id].qty * lines[id].price;
      }, 0);
    }

    function refreshSummary() {
      summary.innerHTML = '';
      var t = total();
      var any = false;
      Object.keys(lines).forEach(function (id) {
        var line = lines[id];
        if (line.qty <= 0) {
          return;
        }
        any = true;
        var row = el('div', 'agend-ev-reg__summary-row');
        row.appendChild(el('span', null, (line.entry.ticket.name || 'Ticket') + ' × ' + line.qty));
        row.appendChild(el('span', null, line.price === 0 ? 'Free' : '$' + (line.qty * line.price).toFixed(2)));
        summary.appendChild(row);
      });
      if (any) {
        var totalRow = el('div', 'agend-ev-reg__summary-row agend-ev-reg__summary-row--total');
        totalRow.appendChild(el('span', null, 'Total'));
        totalRow.appendChild(el('span', null, t === 0 ? 'Free' : '$' + t.toFixed(2)));
        summary.appendChild(totalRow);
        submit.textContent = cfg.cartEnabled ? 'Add to Cart' : (t === 0 ? 'Confirm Registration' : 'Proceed to Payment');
      }
      submit.disabled = !any;
    }

    function attendeeInput(key, type, label, value) {
      var input = textInput(type, label);
      input.value = value[key] || '';
      input.setAttribute('data-attendee-field', key);
      input.addEventListener('input', function () { value[key] = input.value; });
      return input;
    }

    function buildAttendeeRows(line, container) {
      container.innerHTML = '';
      line.questionControls = [];
      for (var i = 0; i < line.qty; i++) {
        var slot = line.attendeeRows[i] = line.attendeeRows[i] || {};
        var rowWrap = el('div', 'agend-ev-reg__attendee');
        rowWrap.appendChild(el('span', 'agend-ev-reg__attendee-idx', 'Attendee ' + (i + 1)));
        rowWrap.appendChild(labelledField('First name', attendeeInput('firstName', 'text', 'First name', slot)));
        rowWrap.appendChild(labelledField('Last name', attendeeInput('lastName', 'text', 'Last name', slot)));
        var email = attendeeInput('email', 'email', cfg.cartEnabled ? 'name@example.com' : 'Attendee email (optional)', slot);
        rowWrap.appendChild(labelledField(cfg.cartEnabled ? 'Attendee email' : 'Attendee email (optional)', email));
        if (attendeeFields.length) {
          var seatAnswersObj = line.attendeeRows[i].answers = line.attendeeRows[i].answers || {};
          var questions = el('div', 'agend-ev-reg__questions');
          line.questionControls[i] = attendeeFields.map(function (field) {
            var control = renderAttendeeField(field, seatAnswersObj);
            questions.appendChild(control.node);
            return control;
          });
          rowWrap.appendChild(questions);
        }
        container.appendChild(rowWrap);
      }
      line.attendeeRows.length = line.qty;
    }

    // Marks every question on the selected seats the gateway would refuse
    // (unanswered and required, or over an answer limit) with an inline
    // message and returns the first, or null when every answer is fine.
    function firstUnansweredQuestion(selectedIds) {
      var first = null;
      selectedIds.forEach(function (id) {
        var line = lines[id];
        (line.questionControls || []).forEach(function (controls, seat) {
          var answers = (line.attendeeRows[seat] && line.attendeeRows[seat].answers) || {};
          (controls || []).forEach(function (control) {
            var problem = answerProblem(control.field, answers[control.field.field_key]);
            control.setError(problem);
            if (problem && !first) first = control;
          });
        });
      });
      return first;
    }

    // The visitor-facing message for a booking the gateway refused with 400
    // VALIDATION_ERROR. details.fields names each problem by seat
    // (beneficiaries.<i>... on register, attendees.<i>... on the cart), so the
    // message names the ticket and attendee number shown on the form, and an
    // answer problem is also marked on the question itself. Returns '' when
    // the details name no seat.
    function seatValidationMessage(failure, lineId) {
      var fields = (failure && failure.details && failure.details.fields) || {};
      var line = lines[lineId];
      var ticketName = (line && line.entry.ticket.name) || 'Ticket';
      var messages = [];
      var first = null;
      Object.keys(fields).forEach(function (path) {
        var match = /^(?:beneficiaries|attendees)\.(\d+)\.(.+)$/.exec(path);
        if (!match) return;
        var seat = Number(match[1]);
        var text = String([].concat(fields[path])[0] || failure.message || 'Check this answer.');
        var key = match[2].indexOf('custom_fields.') === 0 ? match[2].slice('custom_fields.'.length).split('.')[0] : '';
        var controls = line && line.questionControls && line.questionControls[seat];
        (controls || []).forEach(function (control) {
          if (key && control.field.field_key === key) {
            control.setError(text);
            if (!first) first = control;
          }
        });
        messages.push(ticketName + ', attendee ' + (seat + 1) + ': ' + text);
      });
      if (first) first.focus();
      return messages.join(' ');
    }

    // Guest booking is off for this organisation: say so and offer the
    // sign-in link (the member pricing link, which returns to this booking).
    function showSignInRequired() {
      showError('Sign in to book this event. This organisation does not take guest bookings.');
      var link = eventCheckoutSignIn(cfg, event.slug, lines);
      if (link) {
        link.textContent = 'Sign in to book';
        errorBox.appendChild(document.createTextNode(' '));
        errorBox.appendChild(link);
      }
    }

    function showBookingError(err, fallback) {
      submit.disabled = false;
      refreshSummary();
      var failure = err && err.gateway;
      if (failure && failure.details && failure.details.reason === GUEST_SIGN_IN_REASON) {
        showSignInRequired();
        return;
      }
      if (failure && failure.code === 'VALIDATION_ERROR') {
        var message = seatValidationMessage(failure, err.lineId);
        if (message) {
          showError(message);
          return;
        }
      }
      showError((err && err.message) || fallback);
    }

    Promise.all([
      apiGet('/events/' + encodeURIComponent(event.slug) + '/tickets', {}),
      loadAttendeeFields(event.slug),
    ]).then(function (results) {
      var items = unwrapList(results[0]).items;
      attendeeFields = results[1];
      status.style.display = 'none';
      form.style.display = '';
      if (!items.length) {
        status.style.display = '';
        status.textContent = 'No tickets are available for this event.';
        form.style.display = 'none';
        return;
      }
      var freeForEveryone = items.every(function (entry) {
        if ((entry.pricingTiers || []).length) {
          var member = ticketTierValue(entry, 'member_price');
          var guest = ticketTierValue(entry, 'non_member_price');
          var corporate = ticketTierValue(entry, 'corporate_price');
          return member === 0 && guest === 0 && (corporate === 0 || corporate === undefined);
        }
        var ticket = entry.ticket || entry;
        var price = ticket.price == null ? ticket.base_price : ticket.price;
        return price != null && String(price).trim() !== '' && Number(price) === 0;
      });
      if (freeForEveryone) {
        rateNote.textContent = 'Free for members and non-members.';
      } else if (signIn) {
        form.insertBefore(signIn, ticketsSection);
      }
      var buyableCount = 0;
      var needsSignIn = false;
      var anyDescription = false;
      // Ticket id -> the row locked because this member is not eligible yet.
      var awaiting = {};
      // Adds a ticket's row, or puts it where `replaces` (its locked row) sits.
      function addTicket(entry, replaces) {
        var ticket = entry.ticket || entry;
        var price = ticketTierPrice(entry, group);
        var unlimited = entry.isUnlimited === true ||
          (typeof entry.capacityRemaining === 'number' && entry.capacityRemaining >= UNLIMITED_CAPACITY_SENTINEL);
        var cap = unlimited ? null : entry.capacityRemaining;
        var access = ticketAccess(entry);

        var row = el('div', 'agend-ev-reg__ticket');
        var info = el('div', 'agend-ev-reg__ticket-info');
        info.appendChild(el('span', 'agend-ev-reg__ticket-name', ticket.name || 'Ticket'));
        info.appendChild(el('span', 'agend-ev-reg__ticket-price', price === 0 ? 'Free' : '$' + price.toFixed(2)));
        if (typeof cap === 'number') {
          info.appendChild(el('span', 'agend-ev-reg__ticket-cap', cap + ' remaining'));
        }
        var description = access !== 'open' ? ticketDescription(entry) : null;
        if (access !== 'open') {
          info.appendChild(audienceNote(entry, access));
        }
        if (description) {
          info.appendChild(description);
        }
        row.appendChild(info);

        if (!ticketBuyable(access)) {
          row.className += ' agend-ev-reg__ticket--locked';
          anyDescription = anyDescription || !!description;
          needsSignIn = needsSignIn || access === 'signin';
          if (access === 'locked') {
            awaiting[ticket.id] = row;
          }
          ticketsSection.appendChild(row);
          return;
        }
        buyableCount += 1;

        var max = typeof cap === 'number' && cap >= 0 ? Math.min(cap, MAX_SEATS_PER_BOOKING) : MAX_SEATS_PER_BOOKING;
        var savedQty = !replaces && resume && resume.quantities && resume.quantities[ticket.id];
        var qty = Number.isInteger(savedQty) && savedQty > 0 ? Math.min(savedQty, max) : 0;
        var line = { entry: { ticket: ticket, pricingTiers: entry.pricingTiers, audience: entry.audience }, qty: qty, price: price, attendeeRows: [] };
        lines[ticket.id] = line;

        var stepper = el('div', 'agend-ev-reg__stepper');
        var minus = el('button', 'agend-ev-reg__step', '−');
        var qtyLabel = el('span', 'agend-ev-reg__qty', String(line.qty));
        var plus = el('button', 'agend-ev-reg__step', '+');
        var attendees = el('div', 'agend-ev-reg__attendees');

        minus.addEventListener('click', function () {
          if (line.qty > 0) {
            line.qty--;
            qtyLabel.textContent = line.qty;
            buildAttendeeRows(line, attendees);
            refreshSummary();
          }
        });
        plus.addEventListener('click', function () {
          if (line.qty < max) {
            line.qty++;
            qtyLabel.textContent = line.qty;
            buildAttendeeRows(line, attendees);
            refreshSummary();
          }
        });
        stepper.appendChild(minus);
        stepper.appendChild(qtyLabel);
        stepper.appendChild(plus);
        row.appendChild(stepper);
        if (replaces) {
          ticketsSection.replaceChild(row, replaces);
          ticketsSection.insertBefore(attendees, row.nextSibling);
        } else {
          ticketsSection.appendChild(row);
          ticketsSection.appendChild(attendees);
        }
        if (line.qty) buildAttendeeRows(line, attendees);
      }
      items.forEach(function (entry) {
        addTicket(entry);
      });
      if (needsSignIn) {
        var audienceSignIn = el('div', 'agend-ev-audience-signin');
        audienceSignIn.appendChild(memberOnlySignInLink(cfg, event.slug, lines));
        ticketsSection.appendChild(audienceSignIn);
      }
      var noneAvailable = null;
      var withheld = [];
      if (!buyableCount) {
        noneAvailable = el('p', 'agend-ev-reg__none-available', needsSignIn
          ? 'These tickets are only for eligible accounts. Sign in to buy one.'
          : 'You are not eligible for any ticket for this event yet.' + (anyDescription ? ' Each ticket’s description explains how to become eligible.' : ''));
        form.insertBefore(noneAvailable, ticketsSection);
        [rateNote, signIn, buyerSection, summary, submit].forEach(function (node) {
          if (node && node.parentNode) {
            withheld.push(node);
            node.parentNode.removeChild(node);
          }
        });
      }

      // Unlocks, where it sits, a ticket the member has become eligible for,
      // and puts back the booking controls taken away when nothing was buyable.
      function unlockTicket(entry) {
        var id = (entry.ticket || entry).id;
        var lockedRow = awaiting[id];
        delete awaiting[id];
        addTicket(entry, lockedRow);
        if (noneAvailable) {
          form.removeChild(noneAvailable);
          noneAvailable = null;
          withheld.forEach(function (node) {
            var before = node === rateNote || node === signIn ? ticketsSection : (node === submit ? null : errorBox);
            form.insertBefore(node, before);
          });
        }
      }

      function recheckEligibility() {
        if (!document.contains(wrap) || !Object.keys(awaiting).length) return Promise.resolve();
        return apiGet('/events/' + encodeURIComponent(event.slug) + '/tickets', {}).then(function (body) {
          if (!document.contains(wrap)) return;
          unwrapList(body).items.forEach(function (fresh) {
            if (awaiting[(fresh.ticket || fresh).id] && ticketAccess(fresh) === 'eligible') unlockTicket(fresh);
          });
        }).catch(function () { /* a failed read is retried at the next interval */ });
      }
      document.addEventListener('agend:eligibility-confirmed', recheckEligibility);

      // Reads the tickets again while a ticket is locked for a member who is
      // not eligible yet. Stops once none is, at the limit, or when this view
      // has left the page.
      var rechecks = 0;
      function scheduleRecheck() {
        if (!Object.keys(awaiting).length || rechecks >= ELIGIBILITY_RECHECK_LIMIT) {
          return;
        }
        window.setTimeout(function () {
          if (!document.contains(wrap)) {
            return;
          }
          rechecks += 1;
          recheckEligibility().then(scheduleRecheck);
        }, ELIGIBILITY_RECHECK_MS);
      }
      scheduleRecheck();
      if (resume) {
        sessionStorage.removeItem('agend_event_checkout_selection');
        var current = new URL(window.location.href);
        current.searchParams.delete('agend_resume_booking');
        window.history.replaceState(window.history.state, '', current.href);
      }
      refreshSummary();
    }).catch(function () {
      status.style.display = '';
      status.textContent = 'Unable to load tickets.';
      form.style.display = 'none';
    });

    function showError(message) {
      errorBox.style.display = '';
      errorBox.textContent = message;
    }

    submit.addEventListener('click', function () {
      errorBox.style.display = 'none';

      // Cart mode (Agend Apps Shop active): add the selected ticket lines to the
      // shop cart instead of registering and paying immediately. Any per-seat
      // attendee details captured above are transmitted with the line; capture
      // is optional, so seats left blank default to the buyer at fulfilment and
      // can be completed later from the cart view (SPEC-CORE-20260721 US-5.2).
      if (cfg.cartEnabled) {
        var cartSelected = Object.keys(lines).filter(function (id) { return lines[id].qty > 0; });
        if (!cartSelected.length) {
          showError('Select at least one ticket.');
          return;
        }
        var incomplete = Array.prototype.find.call(form.querySelectorAll('.agend-ev-reg__attendee'), function (row) {
          var fields = Array.from(row.querySelectorAll('[data-attendee-field]'));
          return fields.some(function (field) { return field.value.trim(); }) &&
            fields.some(function (field) { return !field.value.trim() || !field.validity.valid; });
        });
        if (incomplete) {
          showError('Enter a first name, last name and valid email for each named attendee, or leave all three fields blank to assign the ticket to the buyer.');
          Array.from(incomplete.querySelectorAll('[data-attendee-field]')).find(function (field) {
            return !field.value.trim() || !field.validity.valid;
          }).focus();
          return;
        }
        var unansweredInCart = firstUnansweredQuestion(cartSelected);
        if (unansweredInCart) {
          showError('Answer the required questions for each attendee.');
          unansweredInCart.focus();
          return;
        }
        submit.disabled = true;
        submit.textContent = 'Adding…';
        // Add lines sequentially so a single guest cart session token (returned
        // on the first add) is set before the next request reuses it.
        var addChain = Promise.resolve();
        cartSelected.forEach(function (id) {
          var line = lines[id];
          addChain = addChain.then(function () {
            return cartAddItem('event_tickets', id, line.qty, cartAttendeesForLine(line, attendeeFields))
              .catch(function (err) {
                if (isAudienceRefusal(err && err.gateway)) {
                  throw new Error(audienceRefusalMessage(line.entry));
                }
                if (err && err.lineId === undefined) err.lineId = id;
                throw err;
              });
          });
        });
        addChain.then(function () {
          document.dispatchEvent(new CustomEvent('agend:cart:updated'));
          if (cfg.cartPageUrl) {
            window.location.assign(cartDestination(cfg));
          } else if (typeof onSuccess === 'function') {
            onSuccess(event, 'cart');
          }
        }).catch(function (err) {
          showBookingError(err, 'Unable to add to cart. Please try again.');
        });
        return;
      }

      var first = buyerFirst.value.trim();
      var email = buyerEmail.value.trim();
      if (!isSignedIn && (!first || !email)) {
        showError('Enter your first name and email to continue.');
        return;
      }
      var selected = Object.keys(lines).filter(function (id) { return lines[id].qty > 0; });
      if (!selected.length) {
        showError('Select at least one ticket.');
        return;
      }
      var missingName = false;
      selected.forEach(function (id) {
        lines[id].attendeeRows.forEach(function (a) {
          if (!a || !(a.firstName || '').trim() || !(a.lastName || '').trim()) {
            missingName = true;
          }
        });
      });
      if (missingName) {
        showError('Enter a first and last name for every attendee.');
        return;
      }
      var unanswered = firstUnansweredQuestion(selected);
      if (unanswered) {
        showError('Answer the required questions for each attendee.');
        unanswered.focus();
        return;
      }

      // A signed-in member's buyer identity is derived server-side from the
      // bearer; the guest buyer object is only sent for anonymous visitors.
      var buyer = isSignedIn ? undefined : {
        email: email,
        first_name: first,
        last_name: buyerLast.value.trim() || undefined,
        phone: buyerPhone.value.trim() || undefined,
      };

      submit.disabled = true;
      submit.textContent = 'Processing…';

      var registrationIds = [];
      var chain = Promise.resolve();
      selected.forEach(function (id) {
        var line = lines[id];
        chain = chain.then(function () {
          return apiPost('/events/' + encodeURIComponent(event.slug) + '/register', {
            ticket_id: id,
            // Display-consistent group; the gateway resolves the authoritative
            // price group server-side whenever the buyer identity is validated.
            price_group: group,
            beneficiaries: line.attendeeRows.map(function (a) {
              return {
                beneficiary_type: 'named',
                beneficiary_name: a.firstName.trim() + ' ' + a.lastName.trim(),
                beneficiary_first_name: a.firstName.trim(),
                beneficiary_last_name: a.lastName.trim(),
                beneficiary_email: (a.email || '').trim() || undefined,
                custom_fields: seatAnswers(attendeeFields, a.answers),
              };
            }),
            buyer: buyer,
          }).then(function (res) {
            var data = unwrapOne(res);
            var regs = (data && data.registrations) || [];
            regs.forEach(function (r) {
              if (r.registrationId || r.id) {
                registrationIds.push(r.registrationId || r.id);
              }
            });
            var failure = gatewayError(res);
            if (isAudienceRefusal(failure)) {
              throw new Error(audienceRefusalMessage(line.entry));
            }
            if (failure) {
              throw bookingError(failure, 'Registration failed.', id);
            }
          });
        });
      });

      chain.then(function () {
        if (!registrationIds.length) {
          throw new Error('Registration could not be completed.');
        }
        if (total() === 0) {
          onSuccess(event, 'free');
          return null;
        }
        var base = new URL(window.location.href);
        base.searchParams.set(DEEP_LINK_PARAM, event.slug);
        var successUrl = new URL(base.toString());
        successUrl.searchParams.set(PAY_PARAM, 'success');
        var cancelUrl = new URL(base.toString());
        cancelUrl.searchParams.set(PAY_PARAM, 'cancel');
        return apiPost('/events/registrations/pay', {
          registration_ids: registrationIds,
          success_url: successUrl.toString(),
          cancel_url: cancelUrl.toString(),
        }).then(function (res) {
          var data = unwrapOne(res);
          var checkoutUrl = data && (data.checkout_url || data.checkoutUrl);
          if (!checkoutUrl) {
            throw bookingError(gatewayError(res), 'Unable to start payment.');
          }
          window.location.href = checkoutUrl;
        });
      }).catch(function (err) {
        showBookingError(err, 'Something went wrong. Please try again.');
      });
    });

    return wrap;
  }

  function cartDestination(cfg) {
    try {
      var destination = new URL(cfg.cartPageUrl, window.location.href);
      var listingPath = cfg.detailBase || cfg.basePath;
      if (listingPath) {
        var listing = new URL(listingPath, window.location.href);
        if (listing.origin === window.location.origin && /^https?:$/.test(listing.protocol)) {
          destination.searchParams.set('continue', listing.href);
        }
      }
      return destination.href;
    } catch (e) {
      return cfg.cartPageUrl;
    }
  }

  // Post-flow confirmation. `mode` is 'cart' when tickets were added to the
  // shop cart (US: shop integration), otherwise a completed registration.
  function renderConfirmation(event, cfg, onBackToEvent, onBackToEvents, mode) {
    var isCart = 'cart' === mode;
    var wrap = el('div', 'agend-ev-reg');
    var panel = el('div', 'agend-ev-reg__confirm');
    panel.appendChild(el('div', 'agend-ev-reg__confirm-tick', '✓'));
    panel.appendChild(el('h2', 'agend-ev-reg__confirm-title', isCart ? 'Added to Cart' : 'Registration Confirmed'));
    panel.appendChild(el('p', 'agend-ev-reg__confirm-text', isCart
      ? 'Your tickets for ' + (event.name || 'this event') + ' have been added to your cart.'
      : 'You are registered for ' + (event.name || 'this event') + '. A confirmation email is on its way.'));
    var actions = el('div', 'agend-ev-reg__confirm-actions');
    if (isCart && cfg.cartPageUrl) {
      var cartLink = el('a', 'agend-ev-detail__cta', 'View Cart');
      cartLink.href = cartDestination(cfg);
      actions.appendChild(cartLink);
      var browseBtn = el('button', 'agend-ev-reg__link', 'Keep browsing events');
      browseBtn.addEventListener('click', onBackToEvents);
      actions.appendChild(browseBtn);
    } else {
      var eventBtn = el('button', 'agend-ev-detail__cta', isCart ? 'Back to Event' : 'View Event');
      eventBtn.addEventListener('click', onBackToEvent);
      var listBtn = el('button', 'agend-ev-reg__link', 'Back to all events');
      listBtn.addEventListener('click', onBackToEvents);
      actions.appendChild(eventBtn);
      actions.appendChild(listBtn);
    }
    panel.appendChild(actions);
    wrap.appendChild(panel);
    return wrap;
  }

  // -- SSR detail hydration -------------------------------------------------

  // When the "Server-rendered detail pages" plugin setting is on, an event
  // detail is rendered server-side into a virtual child page (breadcrumb
  // parenting + SEO). The read-only detail is already in the DOM; here we only
  // layer the interactive flows (registration, post-payment confirmation) onto
  // the server-rendered markup, reusing renderRegistration/renderConfirmation.

  // Hides the read-only detail and mounts an overlay in its place. Returns the
  // overlay node plus a restore() that removes it and shows the detail again.
  function mountSsrOverlay(root, detailEl) {
    detailEl.style.display = 'none';
    var overlay = el('div', 'agend-ev-ssr-overlay');
    root.appendChild(overlay);
    function restore() {
      if (overlay.parentNode) {
        overlay.parentNode.removeChild(overlay);
      }
      detailEl.style.display = '';
    }
    try {
      overlay.scrollIntoView({ behavior: 'smooth', block: 'start' });
    } catch (e) {
      /* scrollIntoView options unsupported — no-op */
    }
    return { overlay: overlay, restore: restore };
  }

  function ssrPayState() {
    try {
      return new URL(window.location.href).searchParams.get(PAY_PARAM);
    } catch (e) {
      return null;
    }
  }

  // Strips the payment-return marker so a refresh does not re-open the
  // confirmation screen.
  function clearSsrPayParam() {
    try {
      var url = new URL(window.location.href);
      url.searchParams.delete(PAY_PARAM);
      window.history.replaceState({}, '', url.toString());
    } catch (e) {
      /* history API unavailable — no-op */
    }
  }

  function openSsrRegistration(root, detailEl, event, cfg) {
    var mount = mountSsrOverlay(root, detailEl);
    mount.overlay.appendChild(renderRegistration(
      event,
      cfg,
      mount.restore,
      function (ev, mode) {
        mount.overlay.innerHTML = '';
        mount.overlay.appendChild(renderConfirmation(
          ev,
          cfg,
          mount.restore,
          function () { window.location.href = cfg.basePath || '/'; },
          mode
        ));
      }
    ));
  }

  // Post-payment return (?agend_pay=success): mirror the client catalogue's
  // showDetail(slug, false, 'success') path so a paid registrant lands on the
  // confirmation screen instead of the plain detail.
  function openSsrConfirmation(root, detailEl, slug, cfg) {
    clearSsrPayParam();
    var mount = mountSsrOverlay(root, detailEl);
    mount.overlay.appendChild(renderDetailSkeleton());
    apiGet('/events/' + encodeURIComponent(slug), { include: 'speakers,sponsors,categories' }).then(function (body) {
      var event = unwrapOne(body);
      mount.overlay.innerHTML = '';
      if (!event || !event.slug) {
        mount.restore();
        return;
      }
      mount.overlay.appendChild(renderConfirmation(
        event,
        cfg,
        mount.restore,
        function () { window.location.href = cfg.basePath || '/'; }
      ));
    }).catch(function () {
      mount.restore();
    });
  }

  // Reveal every enclosing step, including nested Elementor accordions.
  function revealFormStep(node) {
    for (var parent = node && node.parentElement; parent; parent = parent.parentElement) {
      if (parent.tagName === 'DETAILS') {
        parent.open = true;
        var summary = parent.querySelector('summary');
        if (summary) summary.setAttribute('aria-expanded', 'true');
      }
      if (parent.classList.contains('elementor-tab-content')) {
        var title = document.querySelector('[aria-controls="' + parent.id + '"]');
        if (title && title.getAttribute('aria-expanded') !== 'true') title.click();
      }
    }
  }

  function wireGravityForms() {
    var seen = new WeakSet();
    function revealResults() {
      document.querySelectorAll('.agend-events-catalogue .gform_validation_errors, .agend-events-catalogue .gform_validation_error, .agend-events-catalogue .gform_confirmation_wrapper, .agend-events-catalogue [id^="gform_confirmation_message_"]').forEach(function (node) {
        revealFormStep(node);
        var confirmation = node.closest('.gform_confirmation_wrapper') || node;
        if ((node.classList.contains('gform_confirmation_wrapper') || node.id.indexOf('gform_confirmation_message_') === 0) && !seen.has(confirmation)) {
          seen.add(confirmation);
          document.dispatchEvent(new CustomEvent('agend:eligibility-confirmed'));
        }
      });
    }
    document.addEventListener('submit', function (event) {
      if (event.target.matches('.agend-events-catalogue form[id^="gform_"]')) revealFormStep(event.target);
    }, true);
    // Legacy iframe AJAX emits the jQuery event. New AJAX and validation
    // replace form markup; observing that replacement also covers both modes.
    if (window.jQuery) {
      window.jQuery(document).on('gform_confirmation_loaded gform_post_render', revealResults);
    }
    document.addEventListener('gform/post_render', revealResults);
    document.addEventListener('gform/ajax/post_ajax_submission', revealResults);
    document.querySelectorAll('.agend-events-catalogue').forEach(function (root) {
      new MutationObserver(revealResults).observe(root, { childList: true, subtree: true });
    });
    revealResults();
  }

  function refreshDetailTicketAudience(root, slug) {
    return apiGet('/events/' + encodeURIComponent(slug) + '/tickets', {}).then(function (body) {
      unwrapList(body).items.forEach(function (entry) {
        var ticket = entry.ticket || entry;
        root.querySelectorAll('[data-agend-ticket-id]').forEach(function (row) {
          if (row.getAttribute('data-agend-ticket-id') !== String(ticket.id)) return;
          row.querySelectorAll('.agend-ev-audience, .agend-ev-reg__ticket-desc').forEach(function (node) { node.remove(); });
          var access = ticketAccess(entry);
          if (ticketAudience(entry)) {
            row.appendChild(audienceNote(entry, access));
            var description = ticketDescription(entry);
            if (description) row.appendChild(description);
          }
        });
      });
    }).catch(function () { /* keep the current panel if the read fails */ });
  }

  function hydrateSsrDetail(root, cfg, bindsUrl) {
    var detailEl = root.querySelector('.agend-ev-detail');
    if (!detailEl) {
      return;
    }
    var btn = detailEl.querySelector('[data-agend-event-slug]');
    var slug = cfg.deepLink || (btn ? btn.getAttribute('data-agend-event-slug') : '');
    if (!slug) {
      return;
    }
    document.addEventListener('agend:eligibility-confirmed', function () {
      if (document.contains(root)) refreshDetailTicketAudience(root, slug);
    });
    var memberSignIn = detailEl.querySelector('[data-agend-event-member-signin]');
    if (memberSignIn && checkoutSignInDestination(cfg)) {
      signInAndResume(memberSignIn, slug, {});
    }
    // Wire the registration flow onto the "Register Now" button (absent/disabled
    // for sold-out events).
    if (btn && !btn.disabled) {
      btn.addEventListener('click', function () {
        btn.disabled = true;
        apiGet('/events/' + encodeURIComponent(slug), { include: 'speakers,sponsors,categories' }).then(function (body) {
          var event = unwrapOne(body);
          btn.disabled = false;
          if (event && event.slug) {
            openSsrRegistration(root, detailEl, event, cfg);
          }
        }).catch(function () {
          btn.disabled = false;
        });
      });
    }
    // Show the confirmation screen on return from a paid registration. Only
    // the URL-binding instance reads the payment-return param (Decision 2.6).
    if (bindsUrl && btn && !btn.disabled && checkoutSignInState(slug)) {
      btn.click();
    }
    if (bindsUrl && ssrPayState() === 'success') {
      openSsrConfirmation(root, detailEl, slug, cfg);
    }
  }

  // -- Widget orchestration -------------------------------------------------

  // bindsUrl: only the first catalogue instance in document order reads
  // filter/deep-link/payment-return state from window.location and writes it
  // back via the history API (Decision 2.6); later instances keep that state
  // in memory only.
  function initWidget(root, bindsUrl) {
    var cfg;
    try {
      cfg = JSON.parse(root.getAttribute('data-agend-events-config'));
    } catch (e) {
      return;
    }

    // Render event times in the organisation timezone (site-wide, so the same
    // for every widget on the page) rather than the viewer's browser timezone,
    // matching the server-rendered detail.
    if (cfg && typeof cfg.timezone === 'string') {
      orgTimeZone = cfg.timezone;
    }

    // Server-rendered detail page: the read-only detail is already in the DOM;
    // only hydrate the registration flow, never build the catalogue.
    if (cfg && cfg.ssrDetail) {
      hydrateSsrDetail(root, cfg, bindsUrl);
      return;
    }

    var state = { search: '', category: '', type: '', city: '', categories: [], types: [], cities: [], startAfter: '', startBefore: '', page: 1, append: false };

    // Apply inherited site theme (fonts/colours) — live via CSS custom props.
    // The filter template is rendered server-side inside the widget; take it
    // out of the root before the catalogue view replaces the markup, so the
    // same controls survive both the listing and the detail view.
    var serverFilters = root.querySelector('.agend-ev-filter-slot');
    var hasTemplatedFilters = !!(cfg.filterTemplate && serverFilters && serverFilters.querySelector('[data-agend-filter]'));
    // In card-template mode the slot is adopted with the rest of the
    // server markup and is already in the right place; in legacy mode the
    // catalogue view replaces the root, so detach it first.
    if (hasTemplatedFilters && cfg.cardMode !== 'template' && serverFilters.parentNode) {
      serverFilters.parentNode.removeChild(serverFilters);
    }

    applySiteTheme(root, cfg);

    // Card template mode: the first page arrived server-rendered, so adopt
    // that markup (grid, pager, filter slot) instead of rebuilding it, and
    // fetch later pages as rendered fragments.
    var templated = cfg.cardMode === 'template';
    var catalogueEl, status, grid, pager;
    if (templated) {
      catalogueEl = el('div', 'agend-ev-catalogue');
      while (root.firstChild) {
        catalogueEl.appendChild(root.firstChild);
      }
      status = catalogueEl.querySelector('.agend-ev-status') || el('div', 'agend-ev-status');
      grid = catalogueEl.querySelector('.agend-ev-grid') || el('div', 'agend-ev-grid');
      pager = catalogueEl.querySelector('.agend-ev-pager-slot') || el('div', 'agend-ev-pager-slot');
      mountFilters(catalogueEl.querySelector('.agend-ev-filter-slot') || catalogueEl);
      grid.addEventListener('click', onTemplatedCardClick);
    } else {

    // The catalogue view is built once and cached so returning from a detail
    // view preserves the search/filter state and the rendered grid.
    var catalogueEl = el('div', 'agend-ev-catalogue');
    var status = el('div', 'agend-ev-status', 'Loading events…');
    var grid = el('div', 'agend-ev-grid');
    grid.style.setProperty('--agend-ev-cols-desktop', cfg.layout.desktop);
    grid.style.setProperty('--agend-ev-cols-tablet', cfg.layout.tablet);
    grid.style.setProperty('--agend-ev-cols-mobile', cfg.layout.mobile);
    var pager = el('div', 'agend-ev-pager-slot');

    if (cfg.heading && cfg.heading.show) {
      var head = el('div', 'agend-ev-heading');
      if (cfg.heading.title) {
        head.appendChild(el('h2', 'agend-ev-heading__title', cfg.heading.title));
      }
      if (cfg.heading.subtitle) {
        head.appendChild(el('p', 'agend-ev-heading__subtitle', cfg.heading.subtitle));
      }
      catalogueEl.appendChild(head);
    }
    mountFilters(catalogueEl);
    catalogueEl.appendChild(status);
    catalogueEl.appendChild(grid);
    catalogueEl.appendChild(pager);
    }

    // Build the canonical detail URL for a slug. The dedicated Events page
    // (cfg.detailBase) takes priority over everything else: pretty path
    // (/{page}/event/{slug}/) when permalinks are on, else the legacy
    // ?agend_event= query param on that page. With no dedicated page
    // configured, falls back to the host page path (US-1.2), and finally to
    // the legacy query param on the current URL.
    function deepLinkUrl(slug) {
      if (cfg.detailBase) {
        var detailBase = cfg.detailBase;
        if (detailBase.charAt(detailBase.length - 1) !== '/') {
          detailBase += '/';
        }
        if (cfg.prettyLinks) {
          return detailBase + 'event/' + encodeURIComponent(slug) + '/';
        }
        var sep = detailBase.indexOf('?') === -1 ? '?' : '&';
        return detailBase + sep + DEEP_LINK_PARAM + '=' + encodeURIComponent(slug);
      }
      if (cfg.prettyLinks && cfg.basePath) {
        var base = cfg.basePath;
        if (base.charAt(base.length - 1) !== '/') {
          base += '/';
        }
        return base + 'event/' + encodeURIComponent(slug) + '/';
      }
      var url = new URL(window.location.href);
      url.searchParams.set(DEEP_LINK_PARAM, slug);
      return url.toString();
    }

    // Opens an item: in place when the widget is on the detail page (or no
    // dedicated page is configured), otherwise navigates there.
    function mountFilters(target) {
      if (hasTemplatedFilters && window.agendFilters && window.agendFilters.build) {
        // Side placement is a grid on whichever element holds the filter slot
        // and the results. The server put that class on the root, but the
        // catalogue view has since moved those children into catalogueEl, so
        // the class moves with them or the root is left as a grid of one.
        var posClass = 'agend-filters-' + (cfg.filterPosition || 'top');
        root.classList.remove(posClass);
        catalogueEl.classList.add(posClass);
        if (!target.contains(serverFilters)) {
          target.appendChild(serverFilters);
        }
        var scopeCities = null;
        window.agendFilters.build(serverFilters, {
          state: state,
          reload: reloadCatalogue,
          apiGet: apiGet,
          // The City filter's registry source is the saved venues list; answer
          // it with the cities of the events in this catalogue's scope.
          sourceValues: function (path) {
            if (path !== CITY_FILTER_SOURCE) {
              return null;
            }
            scopeCities = scopeCities || loadScopeCities(cfg).then(function (options) {
              return options.map(function (option) {
                return { label: option.label, value: option.values.slice() };
              });
            });
            return scopeCities;
          },
        });
        return;
      }
      buildFilterBar(target, cfg, state, reloadCatalogue);
    }

    function openItem(slug) {
      if (cfg.onDetailPage) {
        showDetail(slug, true);
        return;
      }
      window.location.assign(deepLinkUrl(slug));
    }

    // Templated cards are raw HTML, so clicks are delegated from the grid. A
    // register button inside a card also opens the detail, where the
    // registration flow lives.
    function onTemplatedCardClick(e) {
      var card = e.target.closest ? e.target.closest('[data-agend-slug]') : null;
      if (!card || !grid.contains(card)) {
        return;
      }
      // A link inside the card to anywhere but the card's own detail (a phone
      // number, a website, a calendar file) keeps its own behaviour.
      var inner = e.target.closest('a[href]');
      if (inner && inner !== card && inner.href !== new URL(card.getAttribute('data-agend-href') || '', window.location.href).href) {
        return;
      }
      var slug = card.getAttribute('data-agend-slug');
      if (!slug) {
        return;
      }
      // Off the dedicated page the anchor navigates natively, so middle-click
      // and open-in-new-tab keep working.
      if (!cfg.onDetailPage && card.tagName === 'A') {
        return;
      }
      e.preventDefault();
      openItem(slug);
    }

    function fragmentGet(params) {
      var query = { template: cfg.cardTemplate, detail_page: cfg.hostPageId || 0, card_link_whole: cfg.cardLinkWhole ? 1 : 0 };
      Object.keys(params || {}).forEach(function (key) {
        query[key] = params[key];
      });
      return apiGetFrom(cfg.restBase || '', cfg.fragmentPath, query);
    }

    // Fragments are this plugin's own PHP output with every record value
    // escaped server-side by the field widgets, so they are inserted as-is:
    // the DOMPurify pass used for gateway rich text would strip Elementor's
    // inline styles and data attributes.
    function insertFragments(cards) {
      cards.forEach(function (card) {
        var wrap = document.createElement('div');
        wrap.innerHTML = card.html || '';
        while (wrap.firstChild) {
          grid.appendChild(wrap.firstChild);
        }
      });
      if (window.agendRecordFields && window.agendRecordFields.apply) {
        window.agendRecordFields.apply(grid);
      }
    }

    function setUrlParam(slug) {
      if (!bindsUrl) {
        return;
      }
      try {
        var target;
        if (slug) {
          target = deepLinkUrl(slug);
        } else if (cfg.prettyLinks && cfg.basePath) {
          // Returning to the catalogue: drop the /event/{slug}/ path segment.
          target = cfg.basePath;
        } else {
          var url = new URL(window.location.href);
          url.searchParams.delete(DEEP_LINK_PARAM);
          target = url.toString();
        }
        window.history.pushState({ agendEvent: slug || null }, '', target);
      } catch (e) {
        /* history API unavailable — navigation still works in-page */
      }
    }

    function showCatalogue(updateUrl) {
      root.innerHTML = '';
      root.appendChild(catalogueEl);
      if (updateUrl) {
        setUrlParam(null);
      }
    }

    function showDetail(slug, updateUrl, payState) {
      root.innerHTML = '';
      root.appendChild(renderDetailSkeleton());
      if (updateUrl) {
        setUrlParam(slug);
      }
      apiGet('/events/' + encodeURIComponent(slug), { include: 'speakers,sponsors,categories' }).then(function (body) {
        var event = unwrapOne(body);
        root.innerHTML = '';
        if (!event || !event.slug) {
          root.appendChild(renderNotFound(function () { showCatalogue(true); }));
          return;
        }
        if (payState === 'success') {
          root.appendChild(renderConfirmation(
            event,
            cfg,
            function () { clearPayParam(); showDetail(slug, false); },
            function () { clearPayParam(); showCatalogue(true); }
          ));
          return;
        }
        if (bindsUrl && checkoutSignInState(slug)) {
          showRegistration(event);
          return;
        }
        root.appendChild(renderDetail(event, cfg, function () { showCatalogue(true); }, function (ev) { showRegistration(ev); }));
      }).catch(function () {
        root.innerHTML = '';
        root.appendChild(renderNotFound(function () { showCatalogue(true); }));
      });
    }

    function showRegistration(event) {
      root.innerHTML = '';
      root.appendChild(renderRegistration(
        event,
        cfg,
        function () { showDetail(event.slug, false); },
        function (ev, mode) {
          root.innerHTML = '';
          root.appendChild(renderConfirmation(
            ev,
            cfg,
            function () { showDetail(ev.slug, false); },
            function () { showCatalogue(true); },
            mode
          ));
        }
      ));
    }

    function clearPayParam() {
      if (!bindsUrl) {
        return;
      }
      try {
        var url = new URL(window.location.href);
        url.searchParams.delete(PAY_PARAM);
        window.history.replaceState({}, '', url.toString());
      } catch (e) {
        /* history API unavailable */
      }
    }

    function reloadCatalogue() {
      status.style.display = 'none';
      pager.innerHTML = '';
      // Pending state: one complete row of card placeholders (US: no plain
      // "Loading…" text while data loads).
      if (!state.append) {
        grid.innerHTML = '';
        appendGridSkeletons(grid, cfg);
      }
      var scope = catalogueScope(cfg);
      var params = {
        page: state.page,
        limit: cfg.pagination.perPage,
        search: state.search,
        category: state.category,
        type: state.type,
        city: state.city,
        categories: state.categories,
        types: state.types,
        cities: state.cities,
        categoriesMatch: (cfg.filters && cfg.filters.categoryMatch) || 'any',
        timeframe: scope.timeframe,
        startAfter: state.startAfter,
        startBefore: state.startBefore,
        excludeCategories: scope.excludeCategories,
        excludeVenueTypes: scope.excludeVenueTypes,
        excludeCities: scope.excludeCities,
        excludeCategoriesMatch: scope.excludeCategoriesMatch,
      };
      (templated ? fragmentGet(params) : apiGet('/events', params)).then(function (body) {
        var result = templated
          ? { items: (body && body.cards) || [], pagination: (body && body.meta && body.meta.pagination) || null }
          : unwrapList(body);
        status.style.display = 'none';
        if (!state.append) {
          grid.innerHTML = '';
        }
        state.append = false;
        if (!result.items.length && !grid.childNodes.length) {
          status.style.display = '';
          status.textContent = 'No events found.';
          return;
        }
        if (templated) {
          insertFragments(result.items);
        } else {
          result.items.forEach(function (event) {
            grid.appendChild(renderCard(event, cfg, function (slug) { openItem(slug); }));
          });
        }
        renderPagination(pager, cfg, state, result.pagination, reloadCatalogue);
      }).catch(function () {
        if (!state.append) {
          grid.innerHTML = '';
        }
        status.style.display = '';
        status.textContent = 'Unable to load events.';
      });
    }

    // Deep linking (US-EVT.5): render the detail directly when the URL names an
    // event on initial load, and respond to browser back/forward.
    function currentDeepLink() {
      try {
        // Pretty path form: /{page}/event/{slug}/ (US-1.2).
        if (cfg.prettyLinks) {
          var m = window.location.pathname.match(/\/event\/([^/]+)\/?$/);
          if (m && m[1]) {
            return decodeURIComponent(m[1]);
          }
        }
        // Legacy fallback: ?agend_event= query param.
        return new URL(window.location.href).searchParams.get(DEEP_LINK_PARAM);
      } catch (e) {
        return null;
      }
    }

    if (bindsUrl) {
      window.addEventListener('popstate', function () {
        var slug = currentDeepLink();
        if (slug) {
          showDetail(slug, false);
        } else {
          showCatalogue(false);
        }
      });
    }

    function currentPayState() {
      try {
        return new URL(window.location.href).searchParams.get(PAY_PARAM);
      } catch (e) {
        return null;
      }
    }

    // Server-injected slug (from the rewrite endpoint) wins on first load, then
    // fall back to parsing the URL (pretty path or legacy query param) — only
    // for the instance that binds to the URL (Decision 2.6).
    var deepLinkSlug = cfg.deepLink || (bindsUrl && currentDeepLink());
    var payState = bindsUrl && currentPayState();
    if (templated) {
      // The first page is already in the DOM; only wire pagination, and
      // refetch when the server-side fetch failed.
      renderPagination(pager, cfg, state, cfg.initialPagination || null, reloadCatalogue);
      if (deepLinkSlug) {
        showDetail(deepLinkSlug, false, payState === 'success' ? 'success' : null);
      } else {
        showCatalogue(false);
      }
      if (cfg.initialError) {
        reloadCatalogue();
      }
    } else if (deepLinkSlug) {
      showDetail(deepLinkSlug, false, payState === 'success' ? 'success' : null);
      reloadCatalogue(); // warm the cached catalogue for a snappy Back
    } else {
      showCatalogue(false);
      reloadCatalogue();
    }
  }

  function initAll() {
    var nodes = document.querySelectorAll('.agend-events-catalogue[data-agend-events-config]');
    Array.prototype.forEach.call(nodes, function (root, index) {
      initWidget(root, index === 0);
    });
    wireGravityForms();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initAll);
  } else {
    initAll();
  }
})();
