/**
 * Member Jobs: a signed-in member's job credits, their own job submissions,
 * and the "Post a job" form.
 *
 * Every change goes through the agend-apps/v1/jobs/me routes, which spend or
 * return the member's credit; nothing here decides that. The page markup is
 * the source of truth for the settings (data-agend-member-jobs-config).
 * Everything from the gateway is written as text, never as HTML.
 */
(function () {
  'use strict';

  var EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
  var URL_PATTERN = /^https?:\/\/[^\/\s]+\.[^\/\s]+/i;
  var LIMITS = {
    title: 200,
    reference_number: 100,
    short_description: 500,
    description: 8000,
    company_name: 200,
    company_website: 1000,
    location_city: 100,
    location_state: 100,
    location_postcode: 10,
    location_country: 100,
    application_email: 320,
    application_url: 1000,
    application_instructions: 5000,
    contact_name: 200,
    contact_phone: 50,
  };
  // Answers the routes give that are not about a stale page.
  var OWN_CODES = {
    sign_in: true,
    unavailable: true,
    not_connected: true,
    not_contact: true,
    disabled: true,
    profile_incomplete: true,
    credits_unavailable: true,
    validation_failed: true,
    rate_limited: true,
    not_found: true,
    not_editable: true,
    unconfirmed: true,
    failed: true,
  };
  // Answers that mean the member cannot use the board from here at all.
  var BLOCKING_CODES = { unavailable: true, not_connected: true, not_contact: true, disabled: true, sign_in: true };
  // After a post, how often and how many times to ask whether Agend found a
  // credit for the job: every 3 seconds for up to 30 seconds.
  var POLL_INTERVAL = 3000;
  var POLL_TRIES = 10;
  // The statuses listed under "Current": jobs still on their way to the board
  // or on it. Every other status is listed under "Past".
  var CURRENT = { checking_credit: true, pending: true, published: true };
  // Stroke icons, as the path data of a 24px box.
  var ICONS = { plus: 'M12 5v14M5 12h14', open: 'M7 17 17 7M8 7h9v9' };

  /** An id for one attempt to post a job, kept while its outcome is unknown. */
  function requestId() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') {
      return window.crypto.randomUUID();
    }
    var hex = '';
    for (var i = 0; i < 32; i++) {
      hex += Math.floor(Math.random() * 16).toString(16);
    }
    return hex;
  }

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) {
      node.className = className;
    }
    if (text !== undefined && text !== null && text !== '') {
      node.textContent = String(text);
    }
    return node;
  }

  function icon(name) {
    var ns = 'http://www.w3.org/2000/svg';
    var svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('class', 'agend-member-jobs__icon');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');
    var path = document.createElementNS(ns, 'path');
    path.setAttribute('d', ICONS[name]);
    svg.appendChild(path);
    return svg;
  }

  function trimmed(value) {
    return typeof value === 'string' ? value.trim() : '';
  }

  function nonce() {
    return (window.agendApps && window.agendApps.nonce) || '';
  }

  function format(template, value) {
    return String(template || '').replace('%s', value).replace('%d', value);
  }

  function formatDate(iso) {
    if (!iso) {
      return '';
    }
    var date = new Date(iso);
    if (isNaN(date.getTime())) {
      return '';
    }
    try {
      return date.toLocaleDateString(undefined, { day: 'numeric', month: 'long', year: 'numeric' });
    } catch (e) {
      return date.toDateString();
    }
  }

  /** A stored description (paragraphs of HTML) back to the plain text it was typed as. */
  function htmlToText(html) {
    var marked = String(html || '')
      .replace(/<br\s*\/?>/gi, '\n')
      .replace(/<\/(p|div|li|h[1-6])>/gi, '\n\n');
    // A template's content is inert: nothing in it loads or runs.
    var holder = document.createElement('template');
    holder.innerHTML = marked;
    return (holder.content ? holder.content.textContent : holder.textContent || '')
      .replace(/\n{3,}/g, '\n\n')
      .trim();
  }

  function idsOf(list) {
    var out = [];
    (Array.isArray(list) ? list : []).forEach(function (entry) {
      var id = entry && typeof entry === 'object' ? entry.id : entry;
      if (id) {
        out.push(String(id).toLowerCase());
      }
    });
    return out;
  }

  function request(cfg, method, path, body) {
    var options = {
      method: method,
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-WP-Nonce': nonce() },
    };
    if (body !== undefined) {
      options.headers['Content-Type'] = 'application/json';
      options.body = JSON.stringify(body);
    }
    return fetch(cfg.endpoint + path, options)
      .then(function (res) {
        return res
          .json()
          .catch(function () {
            return {};
          })
          .then(function (json) {
            json = json || {};
            return { status: res.status, ok: res.ok && json.success === true, json: json };
          });
      })
      .catch(function () {
        return { status: 0, ok: false, json: {} };
      });
  }

  function errorText(result, m) {
    var json = result.json || {};
    if ((result.status === 401 || result.status === 403) && !OWN_CODES[json.code]) {
      return m.form.session;
    }
    return json.message || m.form.failed;
  }

  function jobUrl(cfg, slug) {
    if (!cfg.jobsPage || !slug) {
      return '';
    }
    if (cfg.prettyLinks) {
      return cfg.jobsPage.replace(/\/?$/, '/') + 'job/' + encodeURIComponent(slug) + '/';
    }
    try {
      var url = new URL(cfg.jobsPage, window.location.href);
      url.searchParams.set('agend_job', slug);
      return url.toString();
    } catch (e) {
      return '';
    }
  }

  function sampleState(m) {
    var now = new Date();
    var later = new Date(now.getTime() + 30 * 86400000);
    return {
      credits: { available: 2 },
      items: [
        { id: 'sample-1', title: 'Senior Auditor', status: 'published', apply_clicks: 12, submitted_at: now.toISOString(), expires_at: later.toISOString(), location_city: 'Melbourne', location_state: 'VIC', employment_type: 'full-time', location_type: 'hybrid' },
        { id: 'sample-2', title: 'SMSF Accountant', status: 'pending', submitted_at: now.toISOString(), location_city: 'Brisbane', location_state: 'QLD', employment_type: 'full-time', location_type: 'on-site' },
        { id: 'sample-3', title: 'Paraplanner', status: 'rejected', submitted_at: now.toISOString(), location_type: 'remote', employment_type: 'contract', rejection_reason: m.sampleReason },
      ],
    };
  }

  function MemberJobs(root, cfg) {
    this.root = root;
    this.cfg = cfg;
    this.m = cfg.messages || { form: {}, status: {}, actions: {} };
    this.preview = root.getAttribute('data-agend-member-jobs-preview') === '1';
    this.credits = null;
    this.creditsFailed = false;
    this.items = [];
    this.page = 1;
    this.hasMore = false;
    this.blocked = '';
    this.notice = null;
  }

  MemberJobs.prototype.start = function () {
    if (this.preview) {
      var sample = sampleState(this.m);
      this.credits = sample.credits;
      this.items = sample.items;
      this.drawList();
      return;
    }
    this.load();
  };

  // `atLeast`: the fewest credits the panel may show. Withdrawing a job
  // returns its credit, but Agend's count can lag a few seconds behind, so
  // the panel would otherwise still show the credit as spent.
  MemberJobs.prototype.load = function (atLeast) {
    var self = this;
    self.page = 1;
    return Promise.all([request(self.cfg, 'GET', '?page=1'), request(self.cfg, 'GET', '/credits')]).then(function (results) {
      var list = results[0];
      var credits = results[1];

      self.blocked = '';
      if (list.ok) {
        self.items = (list.json.data && list.json.data.items) || [];
        self.hasMore = !!(list.json.data && list.json.data.pagination && list.json.data.pagination.has_next);
      } else if (BLOCKING_CODES[list.json.code]) {
        self.blocked = list.json.message || self.m.loadFailed;
        self.items = [];
      } else {
        self.items = null;
      }

      self.credits = credits.ok ? credits.json.data : null;
      self.creditsFailed = !credits.ok;
      if (self.credits && typeof atLeast === 'number' && self.creditCount() < atLeast) {
        self.credits.available = atLeast;
      }
      if (!credits.ok && BLOCKING_CODES[credits.json.code] && !self.blocked) {
        self.blocked = credits.json.message || self.m.loadFailed;
      }

      self.drawList();
    });
  };

  MemberJobs.prototype.loadMore = function (button) {
    var self = this;
    button.disabled = true;
    request(self.cfg, 'GET', '?page=' + (self.page + 1)).then(function (result) {
      button.disabled = false;
      if (!result.ok) {
        self.say(errorText(result, self.m), true);
        return;
      }
      self.page += 1;
      self.items = self.items.concat((result.json.data && result.json.data.items) || []);
      self.hasMore = !!(result.json.data && result.json.data.pagination && result.json.data.pagination.has_next);
      self.drawList();
    });
  };

  /** Shows a message in the status line, kept across the next redraw. */
  MemberJobs.prototype.say = function (text, isError) {
    this.notice = text ? { text: text, error: !!isError } : null;
    var status = this.root.querySelector('[data-agend-mj-status]');
    if (status) {
      this.paintStatus(status);
      if (text) {
        status.focus();
      }
    }
  };

  MemberJobs.prototype.paintStatus = function (status) {
    status.textContent = this.notice ? this.notice.text : '';
    status.hidden = !this.notice;
    status.classList.toggle('agend-member-jobs__status--error', !!(this.notice && this.notice.error));
  };

  MemberJobs.prototype.statusNode = function () {
    var status = el('p', 'agend-member-jobs__status');
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');
    status.setAttribute('tabindex', '-1');
    status.setAttribute('data-agend-mj-status', '');
    this.paintStatus(status);
    return status;
  };

  MemberJobs.prototype.creditCount = function () {
    return this.credits ? parseInt(this.credits.available, 10) || 0 : null;
  };

  /** The Buy buttons: the configured credit products, or the site's buy page. */
  MemberJobs.prototype.buyLinks = function (className, firstClassName) {
    var cfg = this.cfg;
    var links = [];
    (cfg.buy || []).forEach(function (option, index) {
      var a = el('a', index === 0 && firstClassName ? firstClassName : className, option.label);
      a.href = option.url;
      links.push(a);
    });
    if (!links.length && cfg.buyUrl && cfg.text.buy) {
      var a = el('a', firstClassName || className, cfg.text.buy);
      a.href = cfg.buyUrl;
      links.push(a);
    }
    return links;
  };

  /**
   * The credits panel: the member's balance beside the Buy and Post a job
   * buttons. With no credits it says so, and the first Buy button takes the
   * lead in place of Post a job.
   */
  MemberJobs.prototype.drawCredits = function () {
    var self = this;
    var cfg = self.cfg;
    var m = self.m;
    var count = self.creditCount();

    var panel = el('div', 'agend-member-jobs__credits' + (count === 0 ? ' agend-member-jobs__credits--none' : ''));
    var summary = el('div', 'agend-member-jobs__credits-summary');
    if (count !== null) {
      summary.appendChild(el('span', 'agend-member-jobs__credits-count', String(count)));
    }
    var words = el('div', 'agend-member-jobs__credits-words');
    var label;
    var note = '';
    if (count === null) {
      label = self.creditsFailed ? m.creditsUnknown : '';
    } else if (count === 0) {
      label = m.noCreditsTitle;
      note = cfg.text.noCredits;
    } else {
      label = count === 1 ? m.creditsOne : m.creditsMany;
      note = cfg.text.creditsNote;
    }
    if (label) {
      words.appendChild(el('p', 'agend-member-jobs__credits-text', label));
    }
    if (note) {
      words.appendChild(el('p', 'agend-member-jobs__credits-note', note));
    }
    summary.appendChild(words);
    panel.appendChild(summary);

    var actions = el('div', 'agend-member-jobs__toolbar');
    var links = count === 0
      ? self.buyLinks('agend-member-jobs__button agend-member-jobs__button--secondary', 'agend-member-jobs__button')
      : self.buyLinks('agend-member-jobs__button agend-member-jobs__button--secondary');
    links.forEach(function (link) {
      actions.appendChild(link);
    });
    if (count !== 0) {
      var post = el('button', 'agend-member-jobs__button');
      post.type = 'button';
      post.disabled = self.preview;
      post.appendChild(icon('plus'));
      post.appendChild(document.createTextNode(cfg.text.post));
      post.addEventListener('click', function () {
        self.say('');
        self.drawForm(null);
      });
      actions.appendChild(post);
    }
    if (actions.childNodes.length) {
      panel.appendChild(actions);
    }
    if (count === 0 && links.length) {
      panel.appendChild(el('p', 'agend-member-jobs__note', m.buyNote));
    }
    return panel;
  };

  /** A job's place, employment type and work arrangement on one line. */
  MemberJobs.prototype.metaLine = function (item) {
    var options = (this.m.form && this.m.form.options) || {};
    function label(group, key) {
      key = trimmed(key);
      return key && options[group] && options[group][key] ? options[group][key] : '';
    }
    var place = [trimmed(item.location_city), trimmed(item.location_state)].filter(Boolean).join(' ');
    return [place, label('employment_type', item.employment_type), label('location_type', item.location_type)].filter(Boolean).join(' · ');
  };

  /** The line under a job's submitted date: what has happened to it since. */
  MemberJobs.prototype.dateNote = function (item, status) {
    var m = this.m;
    if ((status === 'published' || status === 'expired') && item.expires_at) {
      return format(m.expiresOn, formatDate(item.expires_at));
    }
    if (status === 'pending') {
      return m.inReview;
    }
    if (status === 'rejected' || status === 'withdrawn') {
      return m.creditReturned;
    }
    if (status === 'filled' || status === 'closed') {
      return m.offBoard;
    }
    return '';
  };

  MemberJobs.prototype.drawList = function () {
    var self = this;
    var cfg = self.cfg;
    var m = self.m;
    var root = self.root;

    root.textContent = '';

    if (cfg.text.heading) {
      root.appendChild(el('h2', 'agend-member-jobs__heading', cfg.text.heading));
    }
    if (cfg.text.intro) {
      root.appendChild(el('p', 'agend-member-jobs__intro', cfg.text.intro));
    }
    root.appendChild(self.statusNode());

    if (self.blocked) {
      root.appendChild(el('p', 'agend-member-jobs__notice', self.blocked));
      return;
    }

    root.appendChild(self.drawCredits());

    if (self.items === null) {
      root.appendChild(el('p', 'agend-member-jobs__notice', m.loadFailed));
      return;
    }

    if (!self.items.length) {
      root.appendChild(el('p', 'agend-member-jobs__empty', m.none));
      return;
    }

    var wrap = el('div', 'agend-member-jobs__table-wrap');
    // at-table-reset: the Agend theme's opt-out from its own table margins and borders.
    var table = el('table', 'agend-member-jobs__table at-table-reset');
    var thead = el('thead');
    var headRow = el('tr');
    [m.columns.job, m.columns.status, m.columns.dates, m.columns.actions].forEach(function (label, index) {
      // The actions column keeps its shaded cell; only its label is hidden.
      var th = index === 3 ? el('th') : el('th', '', label);
      if (index === 3) {
        th.appendChild(el('span', 'agend-member-jobs__sr', label));
      }
      th.scope = 'col';
      headRow.appendChild(th);
    });
    thead.appendChild(headRow);
    table.appendChild(thead);

    // Current jobs first, then past ones, each keeping the order Agend gave.
    var groups = { current: [], past: [] };
    self.items.forEach(function (item) {
      groups[CURRENT[String(item.status || '')] ? 'current' : 'past'].push(item);
    });
    ['current', 'past'].forEach(function (key) {
      var items = groups[key];
      if (!items.length) {
        return;
      }
      var tbody = el('tbody', 'agend-member-jobs__group agend-member-jobs__group--' + key);
      var groupRow = el('tr', 'agend-member-jobs__group-row');
      var heading = el('th', 'agend-member-jobs__group-heading', (m.groups && m.groups[key]) || key);
      heading.colSpan = 4;
      heading.scope = 'rowgroup';
      heading.appendChild(document.createTextNode(' '));
      heading.appendChild(el('span', 'agend-member-jobs__group-count', format(items.length === 1 ? m.jobsOne : m.jobsMany, items.length)));
      groupRow.appendChild(heading);
      tbody.appendChild(groupRow);
      items.forEach(function (item) {
        tbody.appendChild(self.drawItem(item));
      });
      table.appendChild(tbody);
    });
    wrap.appendChild(table);
    root.appendChild(wrap);

    if (self.hasMore) {
      var more = el('button', 'agend-member-jobs__more', m.more);
      more.type = 'button';
      more.addEventListener('click', function () {
        self.loadMore(more);
      });
      root.appendChild(more);
    }
  };

  MemberJobs.prototype.drawItem = function (item) {
    var self = this;
    var m = self.m;
    var status = String(item.status || '');
    var tr = el('tr', 'agend-member-jobs__row agend-member-jobs__row--' + status.replace(/[^a-z-]/g, ''));

    var job = el('td', 'agend-member-jobs__job');
    job.appendChild(el('span', 'agend-member-jobs__title', item.title || ''));
    var meta = self.metaLine(item);
    if (meta) {
      job.appendChild(el('span', 'agend-member-jobs__sub', meta));
    }
    if (status === 'rejected' && item.rejection_reason) {
      job.appendChild(el('span', 'agend-member-jobs__reason', m.reason + ' ' + item.rejection_reason));
    }
    if (status === 'no_credit' || status === 'checking_credit') {
      job.appendChild(el('span', 'agend-member-jobs__sub', status === 'no_credit' ? m.noCreditNote : m.checkingNote));
    }
    tr.appendChild(job);

    var modifier = status.replace(/[^a-z-]/g, '');
    var statusCell = el('td', 'agend-member-jobs__status-cell');
    statusCell.appendChild(el('span', 'agend-member-jobs__badge agend-member-jobs__badge--' + modifier, (m.status && m.status[status]) || status));
    tr.appendChild(statusCell);

    var dates = el('td', 'agend-member-jobs__date');
    var submitted = formatDate(item.submitted_at);
    if (submitted) {
      dates.appendChild(el('span', 'agend-member-jobs__date-line', format(m.submittedOn, submitted)));
    }
    var dateNote = self.dateNote(item, status);
    if (dateNote) {
      dates.appendChild(el('span', 'agend-member-jobs__date-note agend-member-jobs__date-note--' + modifier, dateNote));
    }
    if (typeof item.apply_clicks === 'number' && m.applyClicks) {
      dates.appendChild(el('span', 'agend-member-jobs__date-line agend-member-jobs__clicks', format(m.applyClicks, item.apply_clicks)));
    }
    tr.appendChild(dates);

    var a = m.actions || {};
    var cell = el('td', 'agend-member-jobs__actions-cell');
    var buttons = el('div', 'agend-member-jobs__actions');
    cell.appendChild(buttons);
    tr.appendChild(cell);

    // `danger` marks the actions that take a job off the board or out of review.
    function button(label, onClick, danger) {
      var b = el('button', 'agend-member-jobs__action' + (danger ? ' agend-member-jobs__action--danger' : ''), label);
      b.type = 'button';
      b.disabled = self.preview;
      b.addEventListener('click', onClick);
      buttons.appendChild(b);
      return b;
    }

    // `from` is the label of the action that asked: Cancel puts focus back on it.
    // Focus starts on Cancel, so one Enter press never confirms by accident.
    function confirmThen(question, run, danger, from) {
      buttons.textContent = '';
      buttons.classList.add('agend-member-jobs__actions--confirm');
      buttons.appendChild(el('span', 'agend-member-jobs__confirm', question));
      var yes = button(
        a.yes,
        function () {
          yes.disabled = true;
          no.disabled = true;
          run();
        },
        danger
      );
      var no = button(a.no, function () {
        var fresh = self.drawItem(item);
        tr.parentNode.replaceChild(fresh, tr);
        var back = Array.prototype.filter.call(fresh.querySelectorAll('.agend-member-jobs__action'), function (b) {
          return b.textContent === from;
        })[0];
        if (back) {
          back.focus();
        }
      });
      no.focus();
    }

    if (status === 'pending') {
      button(a.edit, function () {
        self.say('');
        self.drawForm(item);
      });
      button(
        a.withdraw,
        function () {
          confirmThen(
            a.withdrawConfirm,
            function () {
              self.act(item, '/withdraw', {}, a.withdrawn, true);
            },
            true,
            a.withdraw
          );
        },
        true
      );
    } else if (status === 'published') {
      var url = jobUrl(self.cfg, item.slug);
      if (url) {
        var view = el('a', 'agend-member-jobs__action', a.view);
        view.href = url;
        view.appendChild(icon('open'));
        buttons.appendChild(view);
      }
      button(a.filled, function () {
        confirmThen(
          a.filledConfirm,
          function () {
            self.act(item, '/close', { filled: true }, a.closed);
          },
          false,
          a.filled
        );
      });
      button(
        a.close,
        function () {
          confirmThen(
            a.closeConfirm,
            function () {
              self.act(item, '/close', { filled: false }, a.closed);
            },
            true,
            a.close
          );
        },
        true
      );
    } else if ((status === 'rejected' || status === 'withdrawn' || status === 'expired' || status === 'no_credit') && (self.creditCount() || 0) > 0) {
      // A fresh submission prefilled from this one: it uses a new credit.
      button(a.again, function () {
        self.say('');
        self.drawForm(item, true);
      });
    }

    return tr;
  };

  /** Reloads the list and moves focus to its status line. */
  MemberJobs.prototype.reload = function () {
    var self = this;
    return self.load().then(function () {
      var status = self.root.querySelector('[data-agend-mj-status]');
      if (status) {
        status.focus();
      }
    });
  };

  /**
   * Follows a job Agend accepted until its credit check settles, then shows
   * the list: `pending` when a credit paid for it, `no_credit` when none
   * did. A check still running after 30 seconds finishes on its own, and the
   * job's row shows the outcome later.
   */
  MemberJobs.prototype.follow = function (accepted) {
    var self = this;
    var f = self.m.form;
    var tries = 0;

    function settle(status) {
      if (status === 'no_credit') {
        self.notice = { text: f.noCredit, error: true };
      } else if (status === 'checking_credit' || !status) {
        self.notice = { text: f.stillChecking, error: false };
      } else {
        self.notice = { text: self.cfg.text.success, error: false };
      }
      self.reload();
    }

    function ask() {
      tries += 1;
      request(self.cfg, 'GET', '/' + encodeURIComponent(accepted.id)).then(function (result) {
        var status = result.ok && result.json.data ? String(result.json.data.status || '') : '';
        if (status && status !== 'checking_credit') {
          settle(status);
        } else if (!result.ok || tries >= POLL_TRIES) {
          settle('checking_credit');
        } else {
          window.setTimeout(ask, POLL_INTERVAL);
        }
      });
    }

    if (accepted.status && accepted.status !== 'checking_credit') {
      settle(accepted.status);
      return;
    }
    window.setTimeout(ask, POLL_INTERVAL);
  };

  // `returnsCredit`: the action gives the job's credit back (Withdraw).
  MemberJobs.prototype.act = function (item, suffix, body, done, returnsCredit) {
    var self = this;
    var before = self.creditCount();
    request(self.cfg, 'POST', '/' + encodeURIComponent(item.id) + suffix, body).then(function (result) {
      if (result.ok) {
        self.notice = { text: done, error: false };
      } else {
        self.notice = { text: errorText(result, self.m), error: true };
      }
      var atLeast = result.ok && returnsCredit && before !== null ? before + 1 : undefined;
      self.load(atLeast).then(function () {
        var status = self.root.querySelector('[data-agend-mj-status]');
        if (status) {
          status.focus();
        }
      });
    });
  };

  /* ---------------------------------------------------------------- form -- */

  /**
   * The job form. `item` with `asNew` false edits that pending job; with
   * `asNew` true it prefills a new job from it ("Post again").
   */
  MemberJobs.prototype.drawForm = function (item, asNew) {
    var self = this;
    var cfg = self.cfg;
    var f = self.m.form;
    var form = cfg.form || {};
    var hidden = form.hidden || [];
    var required = form.required || [];
    var editing = !!item && !asNew;
    var root = self.root;
    var uid = 'agend-mj-' + Math.random().toString(36).slice(2, 8);
    var controls = {};
    // One id per attempt to post this job, sent as its idempotency key: a
    // retry after an unknown outcome can never post it twice. A refusal
    // starts a new attempt, so a corrected form is never mistaken for it.
    var attempt = requestId();

    root.textContent = '';
    var back = el('button', 'agend-member-jobs__back', f.back);
    back.type = 'button';
    back.addEventListener('click', function () {
      self.say('');
      self.drawList();
    });
    root.appendChild(back);
    root.appendChild(el('h2', 'agend-member-jobs__heading', editing ? f.editHeading : f.newHeading));
    root.appendChild(self.statusNode());

    var formNode = el('form', 'agend-member-jobs__form');
    formNode.noValidate = true;

    function shown(key) {
      return hidden.indexOf(key) === -1;
    }

    function isRequired(key) {
      return required.indexOf(key) !== -1;
    }

    function value(name) {
      return item && item[name] !== undefined && item[name] !== null ? item[name] : '';
    }

    function wrap(name, label, control, need, hint) {
      var box = el('div', 'agend-member-jobs__field agend-member-jobs__field--' + name);
      var labelNode = el('label', 'agend-member-jobs__label', label);
      labelNode.setAttribute('for', control.id);
      if (need) {
        var star = el('span', 'agend-member-jobs__required', ' *');
        star.setAttribute('aria-hidden', 'true');
        labelNode.appendChild(star);
      }
      box.appendChild(labelNode);
      var describedBy = [];
      if (hint) {
        var hintNode = el('p', 'agend-member-jobs__hint', hint);
        hintNode.id = control.id + '-hint';
        describedBy.push(hintNode.id);
        box.appendChild(hintNode);
      }
      box.appendChild(control);
      var error = el('p', 'agend-member-jobs__error');
      error.id = control.id + '-error';
      error.hidden = true;
      describedBy.push(error.id);
      control.setAttribute('aria-describedby', describedBy.join(' '));
      if (need) {
        control.setAttribute('aria-required', 'true');
      }
      box.appendChild(error);
      controls[name] = { input: control, error: error, required: need };
      return box;
    }

    function input(name, type, need, hint) {
      var control = el(type === 'textarea' ? 'textarea' : 'input', 'agend-member-jobs__input');
      control.id = uid + '-' + name;
      control.name = name;
      if (type === 'textarea') {
        control.rows = name === 'description' ? 10 : 3;
      } else {
        control.type = type;
      }
      if (LIMITS[name]) {
        control.maxLength = LIMITS[name];
      }
      var current = value(name);
      control.value = name === 'description' ? htmlToText(current) : String(current);
      return wrap(name, f.labels[name], control, need, hint || (f.hints && f.hints[name]));
    }

    function select(name, options, need, current, label) {
      var control = el('select', 'agend-member-jobs__input');
      control.id = uid + '-' + name;
      control.name = name;
      var blank = el('option', '', f.choose);
      blank.value = '';
      control.appendChild(blank);
      options.forEach(function (option) {
        var node = el('option', '', option.label);
        node.value = option.value;
        if (String(current) === String(option.value)) {
          node.selected = true;
        }
        control.appendChild(node);
      });
      return wrap(name, label || f.labels[name], control, need);
    }

    function optionsOf(map) {
      return Object.keys(map || {}).map(function (key) {
        return { value: key, label: map[key] };
      });
    }

    function section(key) {
      var fieldset = el('fieldset', 'agend-member-jobs__section');
      fieldset.appendChild(el('legend', 'agend-member-jobs__legend', f.sections[key]));
      formNode.appendChild(fieldset);
      return fieldset;
    }

    function row(parent) {
      var r = el('div', 'agend-member-jobs__row');
      parent.appendChild(r);
      return r;
    }

    // The role.
    var role = section('role');
    var r1 = row(role);
    r1.appendChild(input('title', 'text', true));
    if (shown('reference_number')) {
      r1.appendChild(input('reference_number', 'text', isRequired('reference_number')));
    }
    var r2 = row(role);
    r2.appendChild(select('employment_type', optionsOf(f.options.employment_type), true, value('employment_type')));
    r2.appendChild(select('location_type', optionsOf(f.options.location_type), true, value('location_type')));
    if (shown('experience_level')) {
      r2.appendChild(select('experience_level', optionsOf(f.options.experience_level), isRequired('experience_level'), value('experience_level')));
    }

    var categoryIds = idsOf(item && item.categories);
    var r3 = row(role);
    if (shown('category') && (form.categories || []).length) {
      r3.appendChild(
        select(
          'category',
          form.categories.map(function (c) {
            return { value: c.id, label: c.name };
          }),
          isRequired('category'),
          categoryIds[0] || ''
        )
      );
    }

    // Tag questions. Tags a job carries that the form does not show (a
    // second tag from a dropdown question, or one no question offers, such
    // as a tag staff added) are kept as they are.
    var itemTags = idsOf(item && item.tags);
    var offered = {};
    var tagGroups = [];
    (form.tagGroups || []).forEach(function (group, index) {
      var name = 'tags_' + index;
      if (group.style === 'checkboxes') {
        group.tags.forEach(function (tag) {
          offered[String(tag.id).toLowerCase()] = true;
        });
        var box = el('fieldset', 'agend-member-jobs__field agend-member-jobs__field--checks');
        box.appendChild(el('legend', 'agend-member-jobs__label', group.label));
        var boxes = [];
        group.tags.forEach(function (tag) {
          var label = el('label', 'agend-member-jobs__check');
          var check = document.createElement('input');
          check.type = 'checkbox';
          check.value = String(tag.id).toLowerCase();
          check.checked = itemTags.indexOf(check.value) !== -1;
          label.appendChild(check);
          label.appendChild(document.createTextNode(' ' + tag.name));
          box.appendChild(label);
          boxes.push(check);
        });
        r3.appendChild(box);
        tagGroups.push({ checks: boxes });
      } else {
        var current = '';
        group.tags.forEach(function (tag) {
          if (itemTags.indexOf(String(tag.id).toLowerCase()) !== -1 && !current) {
            current = String(tag.id).toLowerCase();
          }
        });
        if (current) {
          offered[current] = true;
        }
        r3.appendChild(
          select(
            name,
            group.tags.map(function (tag) {
              return { value: String(tag.id).toLowerCase(), label: tag.name };
            }),
            !!group.required,
            current,
            group.label
          )
        );
        tagGroups.push({ name: name });
      }
    });
    var keptTags = itemTags.filter(function (id) {
      return !offered[id];
    });

    if (shown('short_description')) {
      role.appendChild(input('short_description', 'textarea', isRequired('short_description')));
    }
    if (shown('description')) {
      role.appendChild(input('description', 'textarea', isRequired('description')));
    }

    // Employer.
    if (shown('company_name') || shown('company_website')) {
      var employer = row(section('employer'));
      if (shown('company_name')) {
        employer.appendChild(input('company_name', 'text', isRequired('company_name')));
      }
      if (shown('company_website')) {
        employer.appendChild(input('company_website', 'url', isRequired('company_website')));
      }
    }

    // Location.
    var locationKeys = ['location_city', 'location_state', 'location_postcode', 'location_country'].filter(shown);
    if (locationKeys.length) {
      var place = row(section('location'));
      locationKeys.forEach(function (key) {
        if (key === 'location_state' && (form.states || []).length) {
          var states = form.states.slice();
          var currentState = String(value('location_state'));
          if (currentState && states.indexOf(currentState) === -1) {
            states.push(currentState);
          }
          place.appendChild(
            select(
              key,
              states.map(function (s) {
                return { value: s, label: s };
              }),
              isRequired(key),
              currentState
            )
          );
        } else {
          place.appendChild(input(key, 'text', isRequired(key)));
        }
      });
    }

    // Salary.
    if (shown('salary')) {
      var pay = section('salary');
      var payRow = row(pay);
      payRow.appendChild(input('salary_min', 'number', isRequired('salary')));
      payRow.appendChild(input('salary_max', 'number', false));
      payRow.appendChild(select('salary_period', optionsOf(f.options.salary_period), false, value('salary_period') || 'annual'));
      ['salary_min', 'salary_max'].forEach(function (name) {
        controls[name].input.min = '0';
        controls[name].input.step = '1';
        controls[name].input.inputMode = 'numeric';
      });
      var showLabel = el('label', 'agend-member-jobs__check');
      var show = document.createElement('input');
      show.type = 'checkbox';
      show.checked = item ? item.show_salary !== false : true;
      showLabel.appendChild(show);
      showLabel.appendChild(document.createTextNode(' ' + f.labels.show_salary));
      pay.appendChild(showLabel);
      controls.show_salary = { checkbox: show };
    }

    // How to apply.
    var applyKeys = [];
    if (shown('application')) {
      applyKeys.push('application_email', 'application_url');
    }
    ['application_instructions', 'contact_name', 'contact_phone'].forEach(function (key) {
      if (shown(key)) {
        applyKeys.push(key);
      }
    });
    if (applyKeys.length) {
      var apply = section('apply');
      var applyRow = null;
      var contactRow = null;
      applyKeys.forEach(function (key) {
        if (key === 'application_instructions') {
          apply.appendChild(input(key, 'textarea', isRequired(key)));
          return;
        }
        var type = key === 'application_email' ? 'email' : key === 'application_url' ? 'url' : key === 'contact_phone' ? 'tel' : 'text';
        // Email and link are one requirement, checked together in validate().
        var need = key === 'application_email' || key === 'application_url' ? false : isRequired(key);
        var target;
        if (key === 'contact_name' || key === 'contact_phone') {
          contactRow = contactRow || row(apply);
          target = contactRow;
        } else {
          applyRow = applyRow || row(apply);
          target = applyRow;
        }
        target.appendChild(input(key, type, need));
      });
    }

    var footer = el('div', 'agend-member-jobs__footer');
    if (!editing) {
      var count = self.creditCount();
      footer.appendChild(el('p', 'agend-member-jobs__note', count === 1 ? f.submitNoteLast : count ? format(f.submitNoteCount, count) : f.submitNote));
    }
    var submit = el('button', 'agend-member-jobs__button', editing ? f.save : f.submit);
    submit.type = 'submit';
    var cancel = el('button', 'agend-member-jobs__link', f.cancel);
    cancel.type = 'button';
    cancel.addEventListener('click', function () {
      self.say('');
      self.drawList();
    });
    footer.appendChild(submit);
    footer.appendChild(cancel);
    formNode.appendChild(footer);
    root.appendChild(formNode);

    function text(name) {
      return controls[name] && controls[name].input ? String(controls[name].input.value || '').trim() : '';
    }

    function setError(name, message) {
      var c = controls[name];
      if (!c || !c.input) {
        return;
      }
      c.error.textContent = message || '';
      c.error.hidden = !message;
      if (message) {
        c.input.setAttribute('aria-invalid', 'true');
      } else {
        c.input.removeAttribute('aria-invalid');
      }
    }

    Object.keys(controls).forEach(function (name) {
      if (controls[name].input) {
        controls[name].input.addEventListener('input', function () {
          setError(name, '');
        });
      }
    });

    function validate() {
      var errors = {};
      Object.keys(controls).forEach(function (name) {
        var c = controls[name];
        if (!c.input) {
          return;
        }
        var v = text(name);
        if (c.required && !v) {
          errors[name] = f.required;
        } else if (v && LIMITS[name] && v.length > LIMITS[name]) {
          errors[name] = f.tooLong;
        }
      });
      if (text('application_email') && !EMAIL_PATTERN.test(text('application_email'))) {
        errors.application_email = f.email;
      }
      ['application_url', 'company_website'].forEach(function (name) {
        if (text(name) && !URL_PATTERN.test(text(name))) {
          errors[name] = f.url;
        }
      });
      ['salary_min', 'salary_max'].forEach(function (name) {
        if (text(name) && !/^\d+$/.test(text(name))) {
          errors[name] = f.number;
        }
      });
      if (!errors.salary_min && !errors.salary_max && text('salary_min') && text('salary_max') && parseInt(text('salary_min'), 10) > parseInt(text('salary_max'), 10)) {
        errors.salary_max = f.salaryRange;
      }
      if (isRequired('application') && shown('application') && !text('application_email') && !text('application_url')) {
        errors.application_email = f.applyNeeded;
      }
      return errors;
    }

    function payload() {
      var body = {};
      Object.keys(controls).forEach(function (name) {
        if (controls[name].input && name !== 'category' && name.indexOf('tags_') !== 0) {
          body[name] = text(name);
        }
      });
      if (controls.show_salary) {
        body.show_salary = !!controls.show_salary.checkbox.checked;
      }
      if (controls.category) {
        // The form shows the job's first category; the choice replaces it
        // and any others the job has are kept.
        var chosen = text('category');
        body.category_ids = (chosen ? [chosen] : []).concat(
          categoryIds.slice(1).filter(function (id) {
            return id !== chosen;
          })
        );
      }
      if (tagGroups.length || keptTags.length) {
        var tags = keptTags.slice();
        tagGroups.forEach(function (group) {
          if (group.checks) {
            group.checks.forEach(function (check) {
              if (check.checked) {
                tags.push(check.value);
              }
            });
          } else if (text(group.name)) {
            tags.push(text(group.name));
          }
        });
        body.tag_ids = tags;
      }
      return body;
    }

    // What the form held when it opened: an edit sends only what changed,
    // so fields the member did not touch (a description staff formatted,
    // say) are never rewritten from the form's plain-text version.
    var initial = editing ? payload() : null;

    function changes(body) {
      var out = {};
      Object.keys(body).forEach(function (key) {
        if (JSON.stringify(body[key]) !== JSON.stringify(initial[key])) {
          out[key] = body[key];
        }
      });
      return out;
    }

    function showErrors(errors) {
      var first = null;
      Object.keys(errors).forEach(function (name) {
        setError(name, errors[name]);
        if (!first && controls[name] && controls[name].input) {
          first = controls[name].input;
        }
      });
      if (first) {
        first.focus();
      }
    }

    formNode.addEventListener('submit', function (event) {
      event.preventDefault();
      if (formNode.getAttribute('aria-busy') === 'true') {
        return;
      }
      Object.keys(controls).forEach(function (name) {
        setError(name, '');
      });

      var errors = validate();
      if (Object.keys(errors).length) {
        self.say(f.fix, true);
        showErrors(errors);
        return;
      }

      var body = editing ? changes(payload()) : payload();
      if (editing && !Object.keys(body).length) {
        self.notice = { text: f.noChanges, error: false };
        self.drawList();
        return;
      }

      formNode.setAttribute('aria-busy', 'true');
      submit.disabled = true;
      self.say(editing ? f.saving : f.sending);

      if (!editing) {
        body.request_id = attempt;
      }

      var send = editing
        ? request(cfg, 'PATCH', '/' + encodeURIComponent(item.id), body)
        : request(cfg, 'POST', '', body);

      send.then(function (result) {
        var json = result.json || {};

        // Posted: Agend is checking for a credit. Keep the form busy and
        // wait for the outcome.
        if (!editing && result.ok && json.data && json.data.id) {
          self.say(f.checking);
          self.follow(json.data);
          return;
        }

        formNode.setAttribute('aria-busy', 'false');
        submit.disabled = false;

        // A new job whose answer never arrived, or arrived without one of
        // our codes (a proxy timeout, a server error page), may have been
        // created. Never offer a second submit: show the list.
        var unknown = !editing && !result.ok && !OWN_CODES[json.code] && (result.status === 0 || result.status >= 500 || !json.code);

        if (result.ok || json.code === 'unconfirmed' || unknown) {
          self.notice = result.ok
            ? { text: editing ? self.m.actions.saved : cfg.text.success, error: false }
            : { text: json.code === 'unconfirmed' ? json.message : f.unconfirmed, error: true };
          self.reload();
          return;
        }

        attempt = requestId();
        if (json.fields) {
          showErrors(json.fields);
        }
        self.say(errorText(result, self.m), true);
      });
    });

    var first = controls.title && controls.title.input;
    if (first) {
      first.focus();
    }
  };

  function parseConfig(root) {
    try {
      return JSON.parse(root.getAttribute('data-agend-member-jobs-config') || '{}');
    } catch (e) {
      return {};
    }
  }

  function init(root) {
    if (root.getAttribute('data-agend-member-jobs-ready') === '1') {
      return;
    }
    var cfg = parseConfig(root);
    if (!cfg.endpoint || !cfg.text) {
      return;
    }
    root.setAttribute('data-agend-member-jobs-ready', '1');
    new MemberJobs(root, cfg).start();
  }

  function initAll() {
    var roots = document.querySelectorAll('.agend-member-jobs[data-agend-member-jobs-config]');
    for (var i = 0; i < roots.length; i++) {
      init(roots[i]);
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initAll);
  } else {
    initAll();
  }

  window.addEventListener('elementor/frontend/init', function () {
    if (window.elementorFrontend && window.elementorFrontend.hooks) {
      window.elementorFrontend.hooks.addAction('frontend/element_ready/agend-member-jobs.default', function ($el) {
        var node = $el && $el[0] ? $el[0] : $el;
        var root = node && node.querySelector ? node.querySelector('.agend-member-jobs[data-agend-member-jobs-config]') : null;
        if (root) {
          init(root);
        }
      });
    }
  });
})();
