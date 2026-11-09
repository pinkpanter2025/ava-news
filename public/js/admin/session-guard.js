/*
 * نشست پنل آوا نیوز (بدون وابستگی، فقط پنل مدیریت).
 *
 * ۱) خروج خودکار فقط بعد از بی‌کاری واقعی: تایپ، کلیک، حرکت موس، اسکرول و لمس «فعالیت» است. تا وقتی کاربر فعال است،
 *    حداکثر هر ۵ دقیقه یک درخواست سبک keepalive نشست را زنده نگه می‌دارد (فقط اگر فعالیتی بوده). همه‌ی تب‌های پنل
 *    زمان‌ها را از localStorage مشترک می‌خوانند؛ فعالیت در یکی همه را زنده نگه می‌دارد.
 * ۲) دو دقیقه پیش از خروج پیام «به‌دلیل بی‌کاری تا ۲ دقیقه دیگر خارج می‌شوید» با دکمه‌ی «ادامه کار».
 * ۳) اگر نشست به هر دلیلی تمام شده و کاربر ذخیره زده (پاسخ ۴۰۱ یا ۴۱۹)، صفحه رفرش نمی‌شود: فرم سر جایش می‌ماند،
 *    پنجره‌ی ورود دوباره باز می‌شود و بعد از ورود، توکن تازه گرفته و همان ذخیره دوباره فرستاده می‌شود.
 * ۴) ذخیره‌ی خودکار پیش‌نویس فرم‌های طولانی (خبر، صفحه) هر ۳۰ ثانیه و هنگام بستن تب یا قطع اینترنت،
 *    هم در مرورگر و هم در سرور.
 */
(function () {
    'use strict';

    /**
     * تصمیم هر تیک (تابع خالص؛ تست: tests/js/session-guard-decide.test.mjs).
     * state: { now, lastActivity, lastPing, deadline, idleMs, warningMs, keepaliveMs }
     * خروجی: 'logout' | 'ping' | 'warn' | 'idle'
     */
    function decide(state) {
        if (state.now >= state.deadline) {
            return 'logout';
        }
        var activeSincePing = state.lastActivity > state.lastPing;
        // کاربر فعال بوده و از آخرین درخواست زنده‌نگه‌داشتن دست‌کم ۵ دقیقه گذشته (یا به لحظه‌ی هشدار رسیده‌ایم)
        if (activeSincePing && (state.now - state.lastPing >= state.keepaliveMs || state.now >= state.deadline - state.warningMs)) {
            return 'ping';
        }
        if (state.now >= state.deadline - state.warningMs) {
            return 'warn';
        }
        return 'idle';
    }
    window.AvaSessionGuardDecide = decide;

    var configElement = document.getElementById('ava-session-config');
    if (!configElement) {
        return;
    }
    var config = JSON.parse(configElement.textContent || '{}');
    var prefix = 'ava-admin:' + config.user + ':';
    var KEYS = { activity: prefix + 'activity', deadline: prefix + 'deadline', ping: prefix + 'ping' };
    var TICK_MS = 15000;
    var ACTIVITY_THROTTLE_MS = 5000;

    function now() {
        return Date.now();
    }

    function read(key) {
        try {
            return Number(window.localStorage.getItem(key)) || 0;
        } catch (error) {
            return 0;
        }
    }

    function write(key, value) {
        try {
            window.localStorage.setItem(key, String(value));
        } catch (error) {
            /* حالت خصوصی مرورگر: فقط همین تب */
        }
    }


    var idleMs = config.idleSeconds * 1000;
    var warningMs = config.warningSeconds * 1000;
    var keepaliveMs = config.keepaliveSeconds * 1000;

    // بارگذاری صفحه خودش فعالیت سرور است
    write(KEYS.activity, now());
    write(KEYS.ping, now());
    write(KEYS.deadline, now() + idleMs);

    var lastActivityWrite = 0;
    function markActivity() {
        var time = now();
        if (time - lastActivityWrite < ACTIVITY_THROTTLE_MS) {
            return;
        }
        lastActivityWrite = time;
        write(KEYS.activity, time);
    }
    ['keydown', 'mousedown', 'mousemove', 'scroll', 'touchstart', 'wheel', 'input'].forEach(function (name) {
        window.addEventListener(name, markActivity, { passive: true, capture: true });
    });

    function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) {
            return meta.getAttribute('content') || '';
        }
        var script = document.querySelector('[data-csrf]');
        return script ? script.getAttribute('data-csrf') || '' : '';
    }

    function setCsrfToken(token) {
        var meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) {
            meta.setAttribute('content', token);
        }
        document.querySelectorAll('[data-csrf]').forEach(function (element) {
            element.setAttribute('data-csrf', token);
        });
        if (window.livewireScriptConfig) {
            window.livewireScriptConfig.csrf = token;
        }
    }

    var pinging = false;
    function ping() {
        if (pinging) {
            return;
        }
        pinging = true;
        write(KEYS.ping, now());
        fetch(config.keepaliveUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': csrfToken(), Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        })
            .then(function (response) {
                if (response.status === 401 || response.status === 419) {
                    openRelogin(null);
                    return null;
                }
                return response.ok ? response.json() : null;
            })
            .then(function (json) {
                if (json && typeof json.remaining_seconds === 'number') {
                    write(KEYS.deadline, now() + json.remaining_seconds * 1000);
                    hideWarning();
                }
            })
            .catch(function () {
                /* قطع اینترنت: تیک بعدی دوباره امتحان می‌کند */
            })
            .finally(function () {
                pinging = false;
            });
    }

    var warning = document.getElementById('ava-idle-warning');
    function showWarning() {
        if (warning && warning.hidden) {
            warning.hidden = false;
            var button = warning.querySelector('[data-ava-continue]');
            if (button) {
                button.focus();
            }
        }
    }
    function hideWarning() {
        if (warning) {
            warning.hidden = true;
        }
    }
    if (warning) {
        warning.querySelector('[data-ava-continue]').addEventListener('click', function () {
            write(KEYS.activity, now());
            ping();
        });
    }

    var loggingOut = false;
    function tick() {
        if (loggingOut || !relogin.hidden) {
            return;
        }
        var action = decide({
            now: now(),
            lastActivity: read(KEYS.activity),
            lastPing: read(KEYS.ping),
            deadline: read(KEYS.deadline),
            idleMs: idleMs,
            warningMs: warningMs,
            keepaliveMs: keepaliveMs,
        });
        if (action === 'logout') {
            loggingOut = true;
            saveDraft(true);
            window.location.href = config.loginUrl;
        } else if (action === 'ping') {
            ping();
        } else if (action === 'warn') {
            showWarning();
        } else {
            hideWarning();
        }
    }
    window.setInterval(tick, TICK_MS);
    // تب دیگر نشست را تمدید کرد: هشدار این تب هم بسته شود
    window.addEventListener('storage', function (event) {
        if (event.key === KEYS.deadline) {
            tick();
        }
    });

    /* ---------- ورود دوباره بدون از دست رفتن فرم ---------- */
    var relogin = document.getElementById('ava-relogin');
    var pendingRetries = [];

    function openRelogin(retry) {
        if (retry) {
            pendingRetries.push(retry);
        }
        saveDraft(true);
        if (!relogin || !relogin.hidden) {
            return;
        }
        hideWarning();
        var frame = relogin.querySelector('[data-ava-login-frame]');
        relogin.hidden = false;
        frame.onload = function () {
            var path = '';
            try {
                path = frame.contentWindow.location.pathname;
            } catch (error) {
                return;
            }
            // بعد از ورود موفق، Filament به صفحه‌ی دیگری (داشبورد) می‌رود
            if (path && path.replace(/\/$/, '') !== new URL(config.loginUrl, window.location.href).pathname.replace(/\/$/, '')) {
                afterRelogin();
            }
        };
        frame.src = config.loginUrl;
    }

    function afterRelogin() {
        fetch(config.tokenUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (response) {
                return response.json();
            })
            .then(function (json) {
                setCsrfToken(json.token);
                write(KEYS.activity, now());
                write(KEYS.ping, now());
                write(KEYS.deadline, now() + json.remaining_seconds * 1000);
                relogin.hidden = true;
                relogin.querySelector('[data-ava-login-frame]').src = 'about:blank';
                var retries = pendingRetries;
                pendingRetries = [];
                retries.forEach(function (retry) {
                    retry();
                });
            });
    }

    /** فراخوانی‌های Livewire یک درخواست ناموفق را برای ارسال دوباره بعد از ورود نگه می‌دارد */
    function retryFromPayload(payload) {
        var body;
        try {
            body = typeof payload === 'string' ? JSON.parse(payload) : payload;
        } catch (error) {
            return null;
        }
        var calls = [];
        (body && body.components ? body.components : []).forEach(function (component) {
            var id = component.snapshot ? JSON.parse(component.snapshot).memo.id : null;
            (component.calls || []).forEach(function (call) {
                if (id && call.method !== '$refresh') {
                    calls.push({ id: id, method: call.method, params: call.params || [] });
                }
            });
        });
        return function () {
            calls.forEach(function (call) {
                var component = window.Livewire && window.Livewire.find(call.id);
                if (component) {
                    // تغییرات فرم هنوز در مرورگر است و با همین فراخوانی دوباره فرستاده می‌شود
                    component.$wire.call.apply(component.$wire, [call.method].concat(call.params));
                }
            });
        };
    }

    document.addEventListener('livewire:init', function () {
        window.Livewire.hook('request', function (request) {
            request.fail(function (failure) {
                if (failure.status === 401 || failure.status === 419) {
                    failure.preventDefault();
                    openRelogin(retryFromPayload(request.payload));
                }
            });
            request.succeed(function () {
                // درخواستی که کاربر زده (نه تازه‌سازی خودکار) سمت سرور فعالیت حساب شده است
                if (typeof request.payload === 'string' && request.payload.indexOf('"$refresh"') === -1) {
                    write(KEYS.ping, now());
                    write(KEYS.deadline, now() + idleMs);
                }
            });
        });

        window.Livewire.on('ava-draft-cleared', function (event) {
            var key = event && (event.key || (event[0] && event[0].key));
            if (key) {
                try {
                    window.localStorage.removeItem(draftStorageKey(key));
                } catch (error) {
                    /* بی‌اثر */
                }
                lastSavedJson = currentDraftJson();
                baselineJson = lastSavedJson;
            }
        });
    });

    /* ---------- ذخیره‌ی خودکار پیش‌نویس ---------- */
    var baselineJson = null;
    var lastSavedJson = null;

    function draftMarker() {
        return document.querySelector('[data-ava-draft-key]');
    }

    function draftStorageKey(key) {
        return 'ava-draft:' + config.user + ':' + key;
    }

    function draftComponent() {
        var marker = draftMarker();
        var root = marker ? marker.closest('[wire\\:id]') : null;
        return root && window.Livewire ? window.Livewire.find(root.getAttribute('wire:id')) : null;
    }

    function currentDraftJson() {
        var component = draftComponent();
        if (!component) {
            return null;
        }
        try {
            return JSON.stringify(component.$wire.get('data'));
        } catch (error) {
            return null;
        }
    }

    function saveDraft(useBeacon) {
        var marker = draftMarker();
        var json = currentDraftJson();
        if (!marker || json === null || json === baselineJson || json === lastSavedJson) {
            return;
        }
        var key = marker.getAttribute('data-ava-draft-key');
        try {
            window.localStorage.setItem(draftStorageKey(key), JSON.stringify({ at: Math.floor(now() / 1000), data: JSON.parse(json) }));
        } catch (error) {
            /* حافظه‌ی مرورگر در دسترس نیست؛ نسخه‌ی سرور کافی است */
        }
        if (useBeacon && navigator.sendBeacon) {
            var form = new FormData();
            form.append('_token', csrfToken());
            form.append('key', key);
            form.append('data', json);
            navigator.sendBeacon(config.draftUrl, form);
            lastSavedJson = json;
            return;
        }
        if (!navigator.onLine) {
            return;
        }
        fetch(config.draftUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken(), Accept: 'application/json' },
            body: JSON.stringify({ key: key, data: JSON.parse(json) }),
        })
            .then(function (response) {
                if (response.ok) {
                    lastSavedJson = json;
                }
            })
            .catch(function () {
                /* قطع اینترنت: نسخه‌ی مرورگر می‌ماند و بعداً فرستاده می‌شود */
            });
    }

    /** پیش‌نویس محلیِ تازه‌تر از سرور (مثلاً از زمان قطع اینترنت) به سرور می‌رود و پیشنهاد بازیابی داده می‌شود */
    function uploadNewerLocalDraft() {
        var marker = draftMarker();
        if (!marker) {
            return;
        }
        var key = marker.getAttribute('data-ava-draft-key');
        var newestServer = Math.max(Number(marker.getAttribute('data-ava-draft-server-at')) || 0, Number(marker.getAttribute('data-ava-draft-record-at')) || 0);
        var local = null;
        try {
            local = JSON.parse(window.localStorage.getItem(draftStorageKey(key)) || 'null');
        } catch (error) {
            local = null;
        }
        if (!local || !local.data || local.at <= newestServer) {
            return;
        }
        fetch(config.draftUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken(), Accept: 'application/json' },
            body: JSON.stringify({ key: key, data: local.data }),
        }).then(function (response) {
            if (response.ok && window.Livewire) {
                window.Livewire.dispatch('ava-draft-uploaded');
            }
        });
    }

    function startDrafts() {
        if (!draftMarker()) {
            return;
        }
        baselineJson = currentDraftJson();
        lastSavedJson = baselineJson;
        uploadNewerLocalDraft();
    }

    document.addEventListener('livewire:initialized', function () {
        window.setTimeout(startDrafts, 1500);
    });
    // ناوبری SPA پنل: فرم تازه، مبنای تازه
    document.addEventListener('livewire:navigated', function () {
        window.setTimeout(startDrafts, 1500);
    });
    window.setInterval(function () {
        saveDraft(false);
    }, config.draftSeconds * 1000);
    window.addEventListener('pagehide', function () {
        saveDraft(true);
    });
    window.addEventListener('beforeunload', function () {
        saveDraft(true);
    });
    window.addEventListener('offline', function () {
        saveDraft(true);
    });
})();
