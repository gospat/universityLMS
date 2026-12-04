<?php
defined('MOODLE_INTERNAL') || die();

function local_ulms_privacy_user_deleted(\core\event\user_deleted $event): void {
    try {
        $userid = (int)$event->relateduserid;
        if ($userid <= 0) {
            return;
        }
        $providerclass = '\\local_ulms_privacy\\privacy\\provider';
        if (class_exists($providerclass) && is_callable([$providerclass, 'purge_user_privacy_fields'])) {
            $providerclass::purge_user_privacy_fields($userid);
        } else {
            global $DB;
            if (empty($DB)) {
                return;
            }
            $fieldnames = ['dob', 'nok_name', 'nok_phone', 'nok_relation', 'ferpa_directory_optout', 'sms_marketing_consent'];
            [$insql, $inparams] = $DB->get_in_or_equal($fieldnames, SQL_PARAMS_NAMED, 'privfn');
            $sql = "SELECT f.id FROM {user_info_field} f WHERE f.shortname {$insql}";
            $fieldids = array_values(array_map('intval', $DB->get_fieldset_sql($sql, $inparams)));
            if (!empty($fieldids)) {
                [$finsql, $finparams] = $DB->get_in_or_equal($fieldids, SQL_PARAMS_NAMED, 'privfid');
                $finparams['udeluser'] = $userid;
                $DB->delete_records_select(
                    'user_info_data',
                    "fieldid {$finsql} AND userid = :udeluser",
                    $finparams
                );
            }
        }
    } catch (\Throwable) {
    }
}

function local_ulms_privacy_extend_navigation(?global_navigation $_navigation = null): void {
    global $PAGE;
    try {
        if (PHP_SAPI === 'cli' || WS_SERVER || AJAX_SCRIPT) {
            return;
        }
        // Spec §5: the consent markup and its inline script are appended to
        // $CFG->additionalhtmlfooter. The function is reached both from the
        // navigation hook and explicitly from the authentication controllers, so
        // without a guard a second call on the same request appends an identical
        // banner — including identical ulms-cc-* element ids — and produces
        // duplicate DOM ids. Emit the panel exactly once per request.
        static $ulmsprivacybanneremitted = false;
        if ($ulmsprivacybanneremitted) {
            return;
        }
        $ulmsprivacybanneremitted = true;
        $consent = null;
        if (isset($_COOKIE['ulms_cookie_consent'])) {
            $decoded = json_decode(base64_decode((string)$_COOKIE['ulms_cookie_consent'], true), true);
            if (is_array($decoded) && isset($decoded['strict'])) {
                $consent = $decoded;
            }
        }
        $showbanner = $consent === null;
        $hasanalytics = is_array($consent) && !empty($consent['analytics']);
        $hasmarketing = is_array($consent) && !empty($consent['marketing']);
        // Phase Two §3: the consent panel markup is emitted on every page so the
        // "Cookie preferences" control can legitimately re-open it without a full
        // page reload. When a choice is already stored the panel starts hidden and
        // reflects the stored choices; when there is no consent it is shown.
        $bannerdisplay = $showbanner ? '' : ' style="display:none"';
        $anachecked = $hasanalytics ? ' checked' : '';
        $mktchecked = $hasmarketing ? ' checked' : '';
        $institutionname = '';
        if (function_exists('ulms_institution_cascade')) {
            $institutionname = (string)ulms_institution_cascade('NAME', [], 'Your University');
        } else {
            $override = (string)(($_ENV['INSTITUTION_NAME'] ?? getenv('INSTITUTION_NAME')) ?: '');
            $institutionname = $override !== '' ? $override : (get_config('core', 'fullname') ?: 'Your University');
        }
        $escname = json_encode($institutionname, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS);
        // Spec §5: the initial notice is compact and offers three equally
        // accessible controls (accept / reject / preferences). The detailed cookie
        // categories live in a dedicated preferences panel that is hidden until
        // the user asks for it. The policy link targets the direct legal route
        // rather than the legacy /cookie-policy path, which is not wired into the
        // request pipeline and bounces anonymous visitors to /sign-in/.
        $policytarget = (new \moodle_url('/local/ulms_privacy/legal.php', ['page' => 'cookie-policy']))->out(false);
        $bannerhtml = <<<BANNERHTML
<div id="ulms-cookie-banner" role="region" aria-label="Cookie consent" aria-live="polite"{$bannerdisplay}>
  <div class="ulms-cc-notice">
    <p class="ulms-cc-notice__text"><span class="ulms-cc-notice__notice--full">We use strictly necessary cookies to run the ULMS. With your consent we also use analytics and marketing cookies. <a class="ulms-cc-notice__policy" href="{$policytarget}">Read the Cookie Policy</a></span><span class="ulms-cc-notice__notice--compact">We use cookies to run the ULMS and, with your consent, for analytics and marketing. <a class="ulms-cc-notice__policy" href="{$policytarget}">Cookie Policy</a></span></p>
    <div class="ulms-banner-actions ulms-cc-notice__actions">
      <button id="ulms-cc-acceptall" type="button" class="ulms-banner-accept-all">Accept all</button>
      <button id="ulms-cc-reject" type="button" class="ulms-banner-reject-nonessential">Reject non-essential</button>
      <button id="ulms-cc-preferences" type="button" class="ulms-banner-preferences" aria-expanded="false" aria-controls="ulms-cc-details">Cookie preferences</button>
    </div>
  </div>
  <div class="ulms-cc-details" id="ulms-cc-details" hidden>
    <fieldset class="ulms-cc-details__fieldset">
      <legend class="ulms-cc-details__legend">Cookie categories</legend>
      <div class="ulms-cc-category">
        <input type="checkbox" id="ulms-cc-strict" checked disabled class="ulms-cc-category__input" aria-describedby="ulms-cc-strict-desc" />
        <div class="ulms-cc-category__body">
          <label class="ulms-cc-category__name" for="ulms-cc-strict">Strictly necessary <span class="ulms-cc-category__tag">Always on</span></label>
          <div class="ulms-cc-category__desc" id="ulms-cc-strict-desc">Authentication, CSRF protection, session state and security.</div>
        </div>
      </div>
      <div class="ulms-cc-category">
        <input type="checkbox" id="ulms-cc-analytics"{$anachecked} class="ulms-cc-category__input" aria-describedby="ulms-cc-analytics-desc" />
        <div class="ulms-cc-category__body">
          <label class="ulms-cc-category__name" for="ulms-cc-analytics">Analytics</label>
          <div class="ulms-cc-category__desc" id="ulms-cc-analytics-desc">Aggregate usage and performance insights. Opt-in only.</div>
        </div>
      </div>
      <div class="ulms-cc-category">
        <input type="checkbox" id="ulms-cc-marketing"{$mktchecked} class="ulms-cc-category__input" aria-describedby="ulms-cc-marketing-desc" />
        <div class="ulms-cc-category__body">
          <label class="ulms-cc-category__name" for="ulms-cc-marketing">Marketing</label>
          <div class="ulms-cc-category__desc" id="ulms-cc-marketing-desc">Relevant programmes and opportunities. Opt-in only.</div>
        </div>
      </div>
    </fieldset>
    <div class="ulms-banner-actions ulms-cc-details__actions">
      <button id="ulms-cc-save" type="button" class="ulms-banner-save-preferences">Save preferences</button>
      <button id="ulms-cc-preferences-close" type="button" class="ulms-banner-preferences-close">Cancel</button>
    </div>
  </div>
</div>
BANNERHTML;
        // §3: a legitimate "Cookie preferences" control. Emitted only when a choice
        // is already stored (i.e. the panel is not being shown). The panel markup
        // itself is always present so this control can re-open it without reload.
        $reopenhtml = '';
        if (!$showbanner) {
            $reopenhtml = '<div class="ulms-cc-reopen-wrap"><button type="button" class="ulms-cc-reopen" data-ulms-cc-reopen="true">Cookie preferences</button></div>';
        }
        $analyticsinject = '';
        if ($hasanalytics) {
            $analyticsinject = "/* ANALYTICS: accepted at preference time. Placeholder for institutional Google Analytics / Matomo script tag. */\n            (function() { try { window.ulmsConsentAnalytics = true; } catch(e) {} })();";
        }
        $marketinginject = '';
        if ($hasmarketing) {
            $marketinginject = "/* MARKETING: accepted at preference time. Placeholder for approved institutional Meta / conversion pixel script tags. */\n            (function() { try { window.ulmsConsentMarketing = true; } catch(e) {} })();";
        }
        $jscode = <<<JSCODE
(function(){
  try {
    var ESC_NAME = {$escname};
    // Review item 4: whether a consent choice was already stored when this page
    // loaded. Used to make Escape dismiss-only for a REOPENED panel, so a choice
    // the user previously saved is never silently overwritten. On a first visit
    // (no stored choice) Escape keeps "dismiss = reject non-essential".
    var hadStoredConsent = false;
    function setConsentCookie(choices) {
      var PL = encodeURIComponent('/');
      try { PL = encodeURIComponent(new URL(document.baseURI || location.href).pathname.replace(/[^\\/]*$/, '')); } catch(e) {}
      var payload = btoa(JSON.stringify({ strict: true, analytics: !!choices.analytics, marketing: !!choices.marketing, ts: Math.floor(Date.now()/1000), v: 1 }));
      var maxAge = 180 * 24 * 60 * 60;
      document.cookie = 'ulms_cookie_consent=' + encodeURIComponent(payload) + '; Max-Age=' + maxAge + '; Path=/; SameSite=Lax; Secure';
    }
    function hideBanner() {
      releaseSpace();
      try { document.body.classList.remove('has-ulms-cookie-banner'); } catch(e) {}
      try {
        var b = document.getElementById('ulms-cookie-banner');
        if (b && b.parentNode) b.parentNode.removeChild(b);
      } catch(e) {}
    }
    // Phase Two §3: the consent panel is fixed to the bottom of the viewport, so
    // without reserving equivalent space the last interactive element on a page
    // (e.g. the login submit button) can sit underneath it. Publish the measured
    // panel height as a CSS custom property so the page can reserve exactly that
    // much space; the panel therefore never permanently obscures content.
    function reserveSpace(banner) {
      try {
        var h = Math.ceil(banner.getBoundingClientRect().height);
        if (h > 0) {
          document.documentElement.style.setProperty('--ulms-cookie-reserve', h + 'px');
        }
      } catch(e) {}
    }
    function releaseSpace() {
      try { document.documentElement.style.removeProperty('--ulms-cookie-reserve'); } catch(e) {}
    }
    // Phase Two §3: the banner is emitted through the theme footer markup, which
    // some host layouts place inside a display:none container (e.g. the footer on
    // public/auth pages). Re-home it to <body> so the consent panel is always
    // presented, and so no ancestor can clip or hide it. Progressive enhancement
    // only - the consent buttons already require JavaScript to function.
    function mountBanner() {
      var b = document.getElementById('ulms-cookie-banner');
      if (!b) return null;
      if (b.parentNode !== document.body) {
        try { document.body.appendChild(b); } catch(e) {}
      }
      return b;
    }
    // Phase Two §3: re-open the consent panel from a legitimate "Cookie
    // preferences" control. The panel markup is always present (it is emitted
    // hidden once a choice is stored), so re-opening only reveals it and shows
    // the stored choices. Consent semantics are unchanged: nothing is accepted,
    // rejected or defaulted by re-opening, and the user must choose again to store
    // a new preference.
    function reopenBanner() {
      var b = mountBanner();
      if (!b) return;
      b.style.display = '';
      try { document.body.classList.add('has-ulms-cookie-banner'); } catch(e) {}
      reserveSpace(b);
      setReopenVisible(false);
      // Spec §5: a visitor who explicitly asks for "Cookie preferences" wants the
      // detailed categories, so reveal them immediately.
      setDetails(true);
      try {
        var f = b.querySelector('input:not([disabled]), button, a[href]');
        if (f) f.focus();
      } catch(e) {}
    }
    // Spec §5: the detailed cookie categories live in a dedicated preferences
    // panel that stays hidden until the user asks for it, so the initial notice
    // remains compact and never obscures the authentication content.
    function setDetails(open) {
      var d = document.getElementById('ulms-cc-details');
      var p = document.getElementById('ulms-cc-preferences');
      if (!d) return;
      if (open) {
        d.removeAttribute('hidden');
      } else {
        d.setAttribute('hidden', 'hidden');
      }
      if (p) { p.setAttribute('aria-expanded', open ? 'true' : 'false'); }
      var b = document.getElementById('ulms-cookie-banner');
      if (b) { reserveSpace(b); }
      if (open) {
        try {
          var f = d.querySelector('input:not([disabled])');
          if (f) f.focus();
        } catch(e) {}
      }
    }
    function setReopenVisible(visible) {
      var rs = document.querySelectorAll('[data-ulms-cc-reopen]');
      for (var i = 0; i < rs.length; i++) { rs[i].hidden = !visible; }
    }
    {$analyticsinject}
    {$marketinginject}
    function initBanner() {
      // The payload is emitted both through js_init_code() and the footer markup,
      // so guard against binding the handlers twice.
      if (window.__ulmsCookieBannerBound) return;
      window.__ulmsCookieBannerBound = true;
      var banner = mountBanner();
      if (!banner) return;
      // The panel is emitted hidden once a choice is stored; in that case expose
      // the "Cookie preferences" re-open control instead of the panel (§3).
      var bannerVisible = (banner.style.display !== 'none');
      hadStoredConsent = !bannerVisible;
      setReopenVisible(!bannerVisible);
      // Reserve layout space equal to the rendered panel height (§3) and keep it
      // in sync if the panel reflows (viewport resize, orientation, zoom). A
      // hidden panel measures zero, so no space is reserved until it is shown.
      reserveSpace(banner);
      try {
        if (window.ResizeObserver) {
          new ResizeObserver(function() { reserveSpace(banner); }).observe(banner);
        }
      } catch(e) {}
      window.addEventListener('resize', function() { reserveSpace(banner); });
      // Review item 4: Escape must not unexpectedly overwrite a previously saved
      // choice. When the panel was re-opened after a choice was stored, Escape now
      // dismisses it WITHOUT writing any cookie (conventional "cancel" semantics);
      // only a first-visit dismiss (no stored choice) records reject-non-essential.
      document.addEventListener('keydown', function(ev) { if (ev.key === 'Escape' || ev.keyCode === 27) { var still = document.getElementById('ulms-cookie-banner'); if (still && still.parentNode && still.style.display !== 'none') { if (hadStoredConsent) { still.style.display = 'none'; try { document.body.classList.remove('has-ulms-cookie-banner'); } catch(e) {} releaseSpace(); setReopenVisible(true); return; } setConsentCookie({strictly_necessary:true,analytics:false,marketing:false}); try { window.dispatchEvent(new CustomEvent('ulms-cookie-consent-changed',{detail:{strict:true,analytics:false,marketing:false,source:'escape'}})); } catch(e) {} hideBanner(); location.reload(); } } });
      function readChoices() {
        return {
          analytics: !!document.getElementById('ulms-cc-analytics').checked,
          marketing: !!document.getElementById('ulms-cc-marketing').checked
        };
      }
      document.getElementById('ulms-cc-acceptall').addEventListener('click', function() {
        setConsentCookie({ analytics: true, marketing: true });
        try { window.dispatchEvent(new CustomEvent('ulms-cookie-consent-changed', {detail:{strict:true,analytics:true,marketing:true,source:'accept-all'}})); } catch(e) {}
        hideBanner(); location.reload();
      });
      document.getElementById('ulms-cc-reject').addEventListener('click', function() {
        setConsentCookie({ analytics: false, marketing: false });
        try { window.dispatchEvent(new CustomEvent('ulms-cookie-consent-changed', {detail:{strict:true,analytics:false,marketing:false,source:'reject'}})); } catch(e) {}
        hideBanner(); location.reload();
      });
      document.getElementById('ulms-cc-save').addEventListener('click', function() {
        var ch = readChoices();
        setConsentCookie(ch);
        try { window.dispatchEvent(new CustomEvent('ulms-cookie-consent-changed', {detail:{strict:true,analytics:ch.analytics,marketing:ch.marketing,source:'save'}})); } catch(e) {}
        hideBanner(); location.reload();
      });
      // Spec §5: the compact notice's "Cookie preferences" control reveals the
      // detailed category panel; "Cancel" returns to the compact notice without
      // storing anything, so no consent choice is ever made by accident.
      var prefscontrol = document.getElementById('ulms-cc-preferences');
      if (prefscontrol) {
        prefscontrol.addEventListener('click', function() { setDetails(true); });
      }
      var closecontrol = document.getElementById('ulms-cc-preferences-close');
      if (closecontrol) {
        closecontrol.addEventListener('click', function() { setDetails(false); });
      }
      // §3: legitimate re-open control(s) — "Cookie preferences".
      var reopencontrols = document.querySelectorAll('[data-ulms-cc-reopen]');
      for (var ri = 0; ri < reopencontrols.length; ri++) {
        reopencontrols[ri].addEventListener('click', function(ev) {
          if (ev && ev.preventDefault) ev.preventDefault();
          reopenBanner();
        });
      }
    }
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', initBanner);
    } else {
      initBanner();
    }
  } catch(e) { try { console.warn('ULMS cookie banner init failed:', e); } catch(_) {} }
})();
JSCODE;
        $injected = '';
        if ($bannerhtml !== '') {
            $injected .= $bannerhtml . "\n";
        }
        if ($reopenhtml !== '') {
            $injected .= $reopenhtml . "\n";
        }
        if ($jscode !== '') {
            $injected .= '<script>' . $jscode . '</script>';
        }
        if ($injected !== '' || true) {
            try {
                if ($PAGE instanceof \moodle_page) {
                    // The #maincontent and #region-main skip-link targets are already emitted
                    // on every page: core_renderer::skip_link_target() prints #maincontent
                    // (registered for 'maincontent' by page_requirements_manager) and every
                    // theme/Boost layout prints id="region-main". Injecting duplicate anchors
                    // into additionalhtmltopofbody therefore produced duplicate DOM ids
                    // site-wide (invalid HTML, WCAG 4.1.1) while still failing to reach the
                    // standalone legal page, which renders its own document and never prints
                    // additionalhtmltopofbody. The injection has been removed.
                    // JS init code always
                    $PAGE->requires->js_init_code($jscode, true);
                    // Banner-specific body class — only while the panel is actually
                    // shown (no stored consent). Re-opening it via the "Cookie
                    // preferences" control adds the class back client-side (§3).
                    if ($showbanner) {
                        $PAGE->add_body_class('has-ulms-cookie-banner');
                    }
                }
            } catch (\Throwable) {
            }
            global $CFG;
            if (empty($CFG->additionalhtmlfooter)) {
                $CFG->additionalhtmlfooter = '';
            }
            if ($injected !== '') {
                $CFG->additionalhtmlfooter .= "\n" . $injected;
            } else {
                $CFG->additionalhtmlfooter .= "\n" . '<script>' . $jscode . '</script>';
            }
        }
    } catch (\Throwable) {
    }
}
