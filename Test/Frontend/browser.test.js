const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../view/frontend/web/js/browser.js'), 'utf8');
const origin = 'https://shop.example';
const endpoint = origin + '/kkhealth_beacon/beacon/collect?___store=international';

function run(options = {}) {
    class ErrorEvent extends Event {}
    const observers = {};
    const reports = [];
    class PerformanceObserver {
        static supportedEntryTypes = options.types ?? ['largest-contentful-paint', 'layout-shift', 'event', 'first-input'];

        constructor(callback) {
            this.callback = callback;
            this.pending = [];
        }

        observe(settings) {
            this.settings = settings;
            observers[settings.type] = this;
        }

        takeRecords() {
            return this.pending.splice(0);
        }

        disconnect() {}
    }

    const window = new EventTarget();
    window.top = window;
    window.PerformanceObserver = PerformanceObserver;
    window.fetch = async (url, request) => {
        reports.push({url, request});
    };
    const document = new EventTarget();
    document.visibilityState = options.visibility ?? 'visible';
    document.currentScript = {dataset: {sample: options.sample ?? '100', endpoint: options.endpoint ?? endpoint}};
    const performance = {
        interactionCount: options.interactions,
        getEntriesByType: () => options.navigation === null ? [] : [
            options.navigation ?? {responseStart: 350, startTime: 0}
        ]
    };
    const math = Object.create(Math);
    math.random = () => options.random ?? 0;
    vm.runInNewContext(source, {
        document, window, performance, location: {origin}, URL, ErrorEvent, Math: math
    });

    return {
        observers,
        reports,
        entries(type, entries) {
            observers[type].callback({getEntries: () => entries});
        },
        runtimeError() {
            window.dispatchEvent(new ErrorEvent('error'));
        },
        resourceError() {
            window.dispatchEvent(new Event('error'));
        },
        hide() {
            document.visibilityState = 'hidden';
            document.dispatchEvent(new Event('visibilitychange'));
            window.dispatchEvent(new Event('pagehide'));
        }
    };
}

test('samples once, flushes records and sends only bounded fields with no credentials or referrer', () => {
    const page = run({interactions: 50});
    assert.equal(page.observers.event.settings.durationThreshold, 16);
    page.entries('largest-contentful-paint', [{startTime: 2011.25}]);
    page.observers['largest-contentful-paint'].pending.push({startTime: 2260.1});
    page.entries('layout-shift', [
        {startTime: 300, value: 0.04},
        {startTime: 900, value: 0.05},
        {startTime: 1300, value: 5, hadRecentInput: true},
        {startTime: 2700, value: 0.02}
    ]);
    page.entries('first-input', [{interactionId: 1, duration: 7}]);
    page.entries('event', [
        {interactionId: 0, duration: 900},
        {interactionId: 9, duration: 600},
        {interactionId: 9, duration: 610},
        {interactionId: 17, duration: 190}
    ]);
    page.runtimeError();
    page.hide();
    assert.equal(page.reports.length, 1);
    assert.equal(page.reports[0].url, endpoint);
    const {request} = page.reports[0];
    assert.equal(request.method, 'POST');
    assert.equal(request.credentials, 'omit');
    assert.equal(request.referrerPolicy, 'no-referrer');
    assert.equal(request.mode, 'cors');
    assert.equal(request.redirect, 'error');
    assert.equal(request.keepalive, true);
    assert.equal(request.headers['Content-Type'], 'application/json');
    assert.equal(request.headers['X-KramKit-Health'], '1');
    assert.deepEqual(JSON.parse(request.body), {error: 1, lcp: 2261, cls: 90, inp: 190, ttfb: 350});
});

test('excludes initially hidden visits, prerendered visits, rejected samples and foreign endpoints', () => {
    for (const options of [
        {visibility: 'hidden'},
        {navigation: {activationStart: 100}},
        {sample: '10', random: 0.12},
        {sample: '0'},
        {endpoint: 'https://elsewhere.example/beacon'}
    ]) {
        const page = run(options);
        page.hide();
        assert.deepEqual(page.reports, []);
        assert.deepEqual(page.observers, {});
    }
});

test('omits unsupported measurements, treats observed zero layout shift as data and ignores resource errors', () => {
    const unsupported = run({types: [], navigation: null});
    unsupported.resourceError();
    unsupported.hide();
    assert.deepEqual(JSON.parse(unsupported.reports[0].request.body), {error: 0});

    const observed = run({interactions: 0});
    observed.hide();
    assert.deepEqual(JSON.parse(observed.reports[0].request.body), {error: 0, cls: 0, ttfb: 350});
});
