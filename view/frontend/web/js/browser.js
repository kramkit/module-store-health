(() => {
    'use strict';

    const script = document.currentScript;
    if (!script || window.top !== window || document.visibilityState !== 'visible' ||
        document.prerendering || typeof window.fetch !== 'function') {
        return;
    }

    const percent = Number(script.dataset.sample);
    if (!Number.isInteger(percent) || percent < 1 || percent > 100 || Math.random() * 100 >= percent) {
        return;
    }
    let endpoint;
    try {
        endpoint = new URL(script.dataset.endpoint);
    } catch (error) {
        return;
    }
    if (endpoint.origin !== location.origin) {
        return;
    }

    const navigation = typeof performance.getEntriesByType === 'function'
        ? performance.getEntriesByType('navigation')[0] : undefined;
    if (navigation && navigation.activationStart > 0) {
        return;
    }

    let hadError = false;
    const recordError = (event) => {
        if (event instanceof ErrorEvent) {
            hadError = true;
        }
    };
    const recordRejection = () => {
        hadError = true;
    };
    window.addEventListener('error', recordError);
    window.addEventListener('unhandledrejection', recordRejection);

    let sent = false;
    let lcp = 0;
    let cls = 0;
    let sessionStart = 0;
    let sessionEnd = 0;
    let sessionScore = 0;
    const slowest = new Map();
    const observers = [];

    function observe(type, consume, options = {}) {
        const Observer = window.PerformanceObserver;
        if (!Observer || !Observer.supportedEntryTypes || !Observer.supportedEntryTypes.includes(type)) {
            return false;
        }
        try {
            const observer = new Observer((list) => list.getEntries().forEach(consume));
            observer.observe({type, buffered: true, ...options});
            observers.push({observer, consume});
            return true;
        } catch (error) {
            return false;
        }
    }

    observe('largest-contentful-paint', (entry) => {
        lcp = Math.max(lcp, entry.startTime);
    });

    const hasCls = observe('layout-shift', (entry) => {
        if (entry.hadRecentInput) {
            return;
        }
        const qualifies = sessionScore > 0 && entry.startTime - sessionEnd < 1000 &&
            entry.startTime - sessionStart < 5000;
        sessionScore = qualifies ? sessionScore + entry.value : entry.value;
        if (!qualifies) {
            sessionStart = entry.startTime;
        }
        sessionEnd = entry.startTime;
        cls = Math.max(cls, sessionScore);
    });

    function recordInteraction(entry) {
        const {interactionId, duration} = entry;
        if (!interactionId || !Number.isFinite(duration)) {
            return;
        }
        if (slowest.has(interactionId) || slowest.size < 50) {
            slowest.set(interactionId, Math.max(slowest.get(interactionId) ?? 0, duration));
            return;
        }
        let fastestId;
        let fastestDuration = duration;
        for (const [id, recordedDuration] of slowest) {
            if (recordedDuration < fastestDuration) {
                fastestId = id;
                fastestDuration = recordedDuration;
            }
        }
        if (fastestId !== undefined) {
            slowest.delete(fastestId);
            slowest.set(interactionId, duration);
        }
    }

    const hasInp = Number.isFinite(performance.interactionCount) &&
        observe('event', recordInteraction, {durationThreshold: 16});
    if (hasInp) {
        observe('first-input', recordInteraction);
    }

    function addTime(report, key, time, min) {
        if (Number.isFinite(time) && time >= min) {
            report[key] = Math.min(120000, Math.ceil(time));
        }
    }

    function send() {
        if (sent) {
            return;
        }
        sent = true;
        for (const {observer, consume} of observers) {
            observer.takeRecords().forEach(consume);
            observer.disconnect();
        }
        window.removeEventListener('error', recordError);
        window.removeEventListener('unhandledrejection', recordRejection);

        const report = {error: hadError ? 1 : 0};
        addTime(report, 'lcp', lcp, Number.MIN_VALUE);
        if (hasCls) {
            report.cls = Math.min(10000, Math.round(cls * 1000));
        }
        if (hasInp && performance.interactionCount > 0) {
            const durations = Array.from(slowest.values()).sort((a, b) => b - a);
            addTime(report, 'inp', durations[Math.floor(performance.interactionCount / 50)], 0);
        }
        if (navigation) {
            addTime(report, 'ttfb', navigation.responseStart - navigation.startTime, Number.MIN_VALUE);
        }
        window.fetch(endpoint.href, {
            method: 'POST',
            // CORS mode preserves the Origin header with a no-referrer request.
            mode: 'cors',
            credentials: 'omit',
            referrerPolicy: 'no-referrer',
            redirect: 'error',
            keepalive: true,
            headers: {'Content-Type': 'application/json', 'X-KramKit-Health': '1'},
            body: JSON.stringify(report)
        }).catch(() => {});
    }

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') {
            send();
        }
    });
    window.addEventListener('pagehide', send, {once: true});
})();
