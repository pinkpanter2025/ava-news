// تست منطق زمان‌بندی اسکریپت نشست پنل (بدون مرورگر): node --test tests/js
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import vm from 'node:vm';

const source = readFileSync(
    new URL('../../public/js/admin/session-guard.js', import.meta.url),
    'utf8',
);
const sandbox = { window: {}, document: { getElementById: () => null } };
vm.runInNewContext(source, sandbox);
const decide = sandbox.window.AvaSessionGuardDecide;

const MIN = 60_000;
const base = { idleMs: 60 * MIN, warningMs: 2 * MIN, keepaliveMs: 5 * MIN };

void test('کاربر فعال هرگز به هشدار یا خروج نمی‌رسد: هر ۵ دقیقه یک بار زنده نگه داشته می‌شود', () => {
    let lastPing = 0;
    let deadline = 60 * MIN;
    let pings = 0;
    // سه ساعت کار مداوم، هر ۱۵ ثانیه یک تیک و فعالیت در هر دقیقه
    for (let now = 15_000; now <= 180 * MIN; now += 15_000) {
        const lastActivity = Math.floor(now / MIN) * MIN;
        const action = decide({
            ...base,
            now,
            lastActivity,
            lastPing,
            deadline,
        });
        assert.notEqual(action, 'logout', `خروج در دقیقه‌ی ${now / MIN}`);
        assert.notEqual(action, 'warn', `هشدار در دقیقه‌ی ${now / MIN}`);
        if (action === 'ping') {
            pings++;
            lastPing = now;
            deadline = now + base.idleMs;
        }
    }
    // حداکثر هر ۵ دقیقه یک درخواست: در ۱۸۰ دقیقه حداکثر ۳۶ بار
    assert.ok(pings <= 36 && pings >= 30, `تعداد ping: ${pings}`);
});

void test('کاربر بی‌کار: هشدار ۲ دقیقه پیش از پایان و خروج سر وقت', () => {
    const state = { ...base, lastActivity: 0, lastPing: 0, deadline: 60 * MIN };
    assert.equal(decide({ ...state, now: 57 * MIN }), 'idle');
    assert.equal(decide({ ...state, now: 58 * MIN }), 'warn');
    assert.equal(decide({ ...state, now: 59.5 * MIN }), 'warn');
    assert.equal(decide({ ...state, now: 60 * MIN }), 'logout');
});

void test('فعالیت بعد از آخرین ping در لحظه‌ی هشدار، به‌جای هشدار نشست را تمدید می‌کند', () => {
    // فعالیت در دقیقه‌ی ۴ (پیش از گذشت ۵ دقیقه از ping قبلی) و بعد بی‌کاری
    const state = {
        ...base,
        lastActivity: 4 * MIN,
        lastPing: 0,
        deadline: 60 * MIN,
    };
    assert.equal(decide({ ...state, now: 4.5 * MIN }), 'idle');
    assert.equal(decide({ ...state, now: 5 * MIN }), 'ping');
});

void test('فعالیت در یک تب، تب دیگر را هم زنده نگه می‌دارد (زمان‌ها از localStorage مشترک)', () => {
    // تب الف ping کرده و مهلت مشترک را جلو برده؛ تب ب که خودش فعالیتی ندارد همان مهلت را می‌بیند
    const shared = {
        ...base,
        lastActivity: 50 * MIN,
        lastPing: 50 * MIN,
        deadline: 110 * MIN,
    };
    assert.equal(decide({ ...shared, now: 70 * MIN }), 'idle');
    assert.equal(decide({ ...shared, now: 108 * MIN }), 'warn');
});
