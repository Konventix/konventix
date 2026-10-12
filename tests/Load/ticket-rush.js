// The ticket rush (ADR-0047 point 6; 0.24.0 Task 13, spec §8): N concurrent
// visitors arrive at a brand, read the landing page and the event page as
// guests, walk into the shop and through the waiting room, sign in once
// admitted, take a ticket and a shirt into the cart and start the checkout.
// How to run it on dev — data, render, apply, collect — is README.md beside
// this file; the Kubernetes Job is k8s/k6-job.yaml.
//
// One VU is one visitor with one account. Each journey starts with an empty
// cookie jar (k6 resets it per iteration), exactly as a fresh browser does,
// so the guest pages can be served from the guest page cache (spec §4b) and
// the waiting room meets a browser it has never seen. A VU makes
// `JOURNEYS_PER_VU` journeys (default 1 on dev) and then idles until the
// scenario ends — a buyer who is done leaves.
//
// Executor: `ramping-vus`, not `ramping-arrival-rate`. The tiers of spec §8
// are concurrent users, and a journey lasts minutes (the queue is part of
// it), so a closed model is the one that holds the tier's number: TARGET_VUS
// people are in the system, RAMP_UP decides how fast they arrive. An
// arrival-rate executor is an open model: when the site slows down it keeps
// starting journeys and the number of people in flight grows without bound
// (up to maxVUs) — that is a different question, and every one of those
// arrivals would also need an account of its own that nobody can size in
// advance.
//
// Sharding: the Job (k8s/k6-job.yaml) runs SHARDS pods, each with
// `--execution-segment` for its slice, so no pod carries more than 2,500
// VUs. Accounts are numbered per shard: shard i uses
// loadtest+(i*block+1) … loadtest+((i+1)*block), block =
// ceil(TARGET_VUS/SHARDS) × JOURNEYS_PER_VU, so no two VUs anywhere ever
// share an account (the login limiter allows five attempts a minute per
// address and account).
//
// The waiting room is honoured the way the app implements it
// (app-modules/commerce/src/WaitingRoom): the gate answers 302 to
// `/waiting-room?ticket=<handoff>` and sets the signed per-brand ticket
// cookie `waiting_room_<brandId>` plus the `wr_client` browser cookie; the
// cookie jar carries both from then on. The holding page is loaded once,
// then `/waiting-room/status` is polled every POLL_INTERVAL seconds (the
// page's own five) until it says `admitted`, and the journey continues at
// its `redirectTo`. A 429 from the gate (a spent cap) is honoured by waiting
// its `Retry-After` and trying again, at most three times. There is no
// X-Forwarded-For: every arrival from one pod is that pod's address, which
// is why the per-IP cap is raised for the test window (README.md).
//
// Redirects are never auto-followed (`redirects: 0`): each hop is a step of
// its own with its own timing, and the next request is built from the
// Location header's path against BASE_URL.
//
// Local rush (compose, `DemoRushSeeder`): with no BASE_URL the defaults
// below are the seeded rush brand's, so
// `docker compose run --rm k6 run /scripts/ticket-rush.js` still runs the
// old fixture (with `ACCOUNT_PROVIDER=null`, the local hosted checkout) and
// writes results/summary.json for RushResultTest.
import { check, group, sleep } from 'k6';
import exec from 'k6/execution';
import http from 'k6/http';
import { Counter, Trend } from 'k6/metrics';

const LOCAL = !__ENV.BASE_URL;

function intEnv(name, fallback) {
    const value = parseInt(__ENV[name] || '', 10);

    return Number.isFinite(value) ? value : fallback;
}

function numEnv(name, fallback) {
    const value = parseFloat(__ENV[name] || '');

    return Number.isFinite(value) ? value : fallback;
}

const BASE_URL = (__ENV.BASE_URL || 'http://laravel.test').replace(/\/+$/, '');
// Only for the local compose network, where the service name is not the
// brand's host. Never set on dev: the brand host itself is the BASE_URL.
const HOST_HEADER = __ENV.HOST_HEADER !== undefined ? __ENV.HOST_HEADER : LOCAL ? 'rush.localhost' : '';

const TARGET_VUS = intEnv('TARGET_VUS', LOCAL ? 40 : 1000);
const SHARDS = Math.max(1, intEnv('SHARDS', 1));
const SHARD_INDEX = intEnv('SHARD_INDEX', 0);
const JOURNEYS_PER_VU = Math.max(1, intEnv('JOURNEYS_PER_VU', LOCAL ? 25 : 1));
const TIER = __ENV.TIER || String(TARGET_VUS);

const RAMP_UP = __ENV.RAMP_UP || '1m';
const HOLD = __ENV.HOLD || '20m';
const RAMP_DOWN = __ENV.RAMP_DOWN || '30s';
const THINK_MIN = numEnv('THINK_MIN', 1);
const THINK_MAX = numEnv('THINK_MAX', 3);
const POLL_INTERVAL = numEnv('POLL_INTERVAL', 5);
const ADMISSION_TIMEOUT = numEnv('ADMISSION_TIMEOUT', 900);

// Defaults are DemoRushSeeder's (local); on dev `konventix:load-test
// prepare` prints the values to pass.
const EVENT_SLUG = __ENV.EVENT_SLUG || 'rush-night';
const EVENT_ID = __ENV.EVENT_ID || '01M1206XWZPSXJPXXBNJ9ZYJC0';
const TYPE_ID = __ENV.TYPE_ID || '01M1206XWZPSXJPXXBNJ9ZYJC1';
const PRODUCT_SLUG = __ENV.PRODUCT_SLUG || 'rush-shirt';
const USER_EMAIL = __ENV.USER_EMAIL || (LOCAL ? 'rush+{n}@konventix.test' : 'loadtest+{n}@example.test');
const USER_PASSWORD = __ENV.USER_PASSWORD || (LOCAL ? 'password' : '');
const USER_COUNT = intEnv('USER_COUNT', 0);
// bank_transfer on dev: the checkout writes the order, a pending payment
// and the instructions mail and calls no PSP (ADR-0071). `null` locally,
// where LocalHostedCheckoutAdapter stands in for a hosted page.
const ACCOUNT_PROVIDER = __ENV.ACCOUNT_PROVIDER || (LOCAL ? 'null' : 'bank_transfer');
const SUMMARY_FILE = __ENV.SUMMARY_FILE || (LOCAL ? '/scripts/results/summary.json' : '');

const REGISTER_PATH = `/events/${EVENT_ID}/register/${TYPE_ID}`;
const PRODUCT_PATH = `/shop/${PRODUCT_SLUG}`;

// Every step of a journey, in order. Each one is a `step` tag on its
// requests and a submetric threshold below, so the summary reports
// p50/p95/p99 per step (k6 only computes submetrics a threshold names).
const STEPS = [
    'landing',
    'event_page',
    'shop_gate',
    'waiting_room_page',
    'waiting_room_status',
    'shop_admitted',
    'login_page',
    'login',
    'ticket_form',
    'ticket_submit',
    'add_to_cart',
    'cart',
    'choose_payment',
    'confirm',
    'checkout_start',
    'consent_page',
    'consent_submit',
];

const serverErrors = new Counter('server_errors');
const admitted = new Counter('admitted');
const waitingRoomRefused = new Counter('waiting_room_refused');
const consentDetours = new Counter('consent_detours');
const ticketsWaitlisted = new Counter('tickets_waitlisted');
const stockSoldOut = new Counter('stock_sold_out');
const checkoutsStarted = new Counter('checkouts_started');
const journeysAbandoned = new Counter('journeys_abandoned');
const pageCacheHits = new Counter('page_cache_hits');
const waitingRoomWait = new Trend('waiting_room_wait', true);

// A legitimate answer in this flow is a page or JSON (200) or a redirect
// the script follows by hand (302); everything else counts against
// http_req_failed. The gate's 429 is counted on its own instead.
http.setResponseCallback(http.expectedStatuses(200, 302));

const stepThresholds = {};

for (const step of STEPS) {
    stepThresholds[`http_req_duration{step:${step}}`] = ['p(95)>=0'];
}

export const options = {
    scenarios: {
        rush: {
            executor: 'ramping-vus',
            startVUs: 0,
            stages: [
                { duration: RAMP_UP, target: TARGET_VUS },
                { duration: HOLD, target: TARGET_VUS },
                { duration: RAMP_DOWN, target: 0 },
            ],
            gracefulRampDown: '30s',
            gracefulStop: '30s',
        },
    },
    summaryTrendStats: ['avg', 'min', 'med', 'max', 'p(90)', 'p(95)', 'p(99)', 'count'],
    // Spec §8 pass criteria. Oversell is checked in the database afterwards
    // (`konventix:load-test report`), not here.
    thresholds: {
        ...stepThresholds,
        http_req_failed: [
            'rate<0.01',
            // Safety net, not a criterion: a tier that is failing one request
            // in ten after its first minute stops itself instead of burning
            // the rest of the window.
            { threshold: 'rate<0.10', abortOnFail: true, delayAbortEval: '1m' },
        ],
        server_errors: ['count==0'],
        waiting_room_refused: ['count==0'],
        checks: ['rate>0.99'],
        'http_req_duration{step:landing}': ['p(95)<300'],
        'http_req_duration{step:event_page}': ['p(95)<300'],
        'http_req_duration{step:checkout_start}': ['p(95)<2000'],
    },
};

export function setup() {
    if (!USER_PASSWORD) {
        throw new Error('USER_PASSWORD is not set (the password `konventix:load-test prepare` gave the users).');
    }

    const block = Math.ceil(TARGET_VUS / SHARDS) * JOURNEYS_PER_VU;

    if (USER_COUNT > 0 && block * SHARDS > USER_COUNT) {
        throw new Error(`${block * SHARDS} accounts needed (SHARDS ${SHARDS} × ${block}), only ${USER_COUNT} prepared.`);
    }
}

function think() {
    sleep(THINK_MIN + Math.random() * Math.max(0, THINK_MAX - THINK_MIN));
}

function pathOf(location) {
    if (!location) {
        return null;
    }

    const path = location.replace(/^https?:\/\/[^/]+/, '');

    return path === '' ? '/' : path;
}

function headers(extra) {
    const base = { Accept: 'text/html,application/xhtml+xml' };

    if (HOST_HEADER) {
        base.Host = HOST_HEADER;
    }

    return Object.assign(base, extra || {});
}

function send(method, path, body, step, extra, expectedStatuses) {
    const params = {
        headers: headers(extra),
        redirects: 0,
        // `name` folds every ULID and handoff token into one URL per step.
        tags: { step, name: step },
    };

    if (expectedStatuses) {
        params.responseCallback = http.expectedStatuses(...expectedStatuses);
    }

    const res = http.request(method, `${BASE_URL}${path}`, body, params);

    if (res.status >= 500) {
        serverErrors.add(1, { step });
    }

    return res;
}

function get(path, step, extra, expectedStatuses) {
    return send('GET', path, null, step, extra, expectedStatuses);
}

function post(path, body, step, extra) {
    return send('POST', path, body, step, Object.assign({ 'X-XSRF-TOKEN': xsrfToken() }, extra || {}));
}

/**
 * The raw XSRF-TOKEN cookie, url-decoded once — what a browser's XHR client
 * sends back as X-XSRF-TOKEN. Read before every POST: signing in
 * regenerates the session and its token.
 */
function xsrfToken() {
    const cookies = http.cookieJar().cookiesForURL(`${BASE_URL}/`);
    const raw = cookies['XSRF-TOKEN'] && cookies['XSRF-TOKEN'][0];

    return raw ? decodeURIComponent(raw) : '';
}

/** The Inertia page's props from `<script data-page="app" …>`, or null. */
function inertiaProps(res) {
    const match = typeof res.body === 'string' ? res.body.match(/<script data-page="app" type="application\/json">([\s\S]*?)<\/script>/) : null;

    if (!match) {
        return null;
    }

    try {
        return JSON.parse(match[1]).props;
    } catch {
        return null;
    }
}

function locationOf(res) {
    return pathOf(res.headers.Location || res.headers.location || '');
}

function form(fields) {
    return Object.keys(fields)
        .map((key) => {
            const value = fields[key];

            return Array.isArray(value)
                ? value.map((item) => `${encodeURIComponent(key)}%5B%5D=${encodeURIComponent(item)}`).join('&')
                : `${encodeURIComponent(key)}=${encodeURIComponent(value)}`;
        })
        .join('&');
}

const FORM = { 'Content-Type': 'application/x-www-form-urlencoded' };

/**
 * A gate that still owes agreement to a text sends the buyer to
 * `/policies-required` (Compliance); a buyer reads it and agrees, and the
 * journey goes on. `prepare` agrees to the unbound texts up front, so this
 * only happens for a bound contract text — counted, so the report can say.
 * Returns true when it agreed and the caller should repeat its request.
 */
function agreeIfAsked(res, step) {
    const location = locationOf(res);

    if (res.status !== 302 || !location || !location.startsWith('/policies-required')) {
        return false;
    }

    consentDetours.add(1, { step });

    const page = get(location, 'consent_page');
    const props = inertiaProps(page);
    const ids = props && Array.isArray(props.versions) ? props.versions.map((version) => version.id) : [];

    if (ids.length === 0) {
        return false;
    }

    post('/consents', form({ versionIds: ids, captureContext: 'consent_form' }), 'consent_submit', FORM);

    return true;
}

function abandon(reason) {
    journeysAbandoned.add(1, { reason });
}

/**
 * Through the waiting room. Returns the path to continue at once admitted,
 * or null when the journey has to give up.
 */
function passWaitingRoom() {
    let res = null;

    for (let attempt = 0; attempt < 3; attempt++) {
        res = get(PRODUCT_PATH, 'shop_gate', null, [200, 302, 429]);

        if (res.status !== 429) {
            break;
        }

        waitingRoomRefused.add(1);
        const retryAfter = parseInt(res.headers['Retry-After'] || '60', 10);

        if (retryAfter > ADMISSION_TIMEOUT) {
            return null;
        }

        sleep(retryAfter);
    }

    if (res.status === 200) {
        // The waiting room is off, or this browser is already admitted.
        return PRODUCT_PATH;
    }

    const holding = locationOf(res);

    if (!check(res, { 'the gate sends a new visitor to the waiting room': (r) => r.status === 302 && holding !== null && holding.startsWith('/waiting-room') })) {
        return null;
    }

    res = get(holding, 'waiting_room_page');
    check(res, { 'the holding page loads': (r) => r.status === 200 || r.status === 302 });

    // Already admitted between the gate and the holding page: the page
    // redirects straight on.
    if (res.status === 302) {
        admitted.add(1);

        return locationOf(res) || PRODUCT_PATH;
    }

    const queuedAt = Date.now();

    while ((Date.now() - queuedAt) / 1000 < ADMISSION_TIMEOUT) {
        sleep(POLL_INTERVAL * (0.9 + Math.random() * 0.2));
        res = get('/waiting-room/status', 'waiting_room_status', { Accept: 'application/json' });

        let status = null;

        try {
            status = res.status === 200 ? res.json() : null;
        } catch {
            status = null;
        }

        if (status && status.admitted) {
            admitted.add(1);
            waitingRoomWait.add(Date.now() - queuedAt);

            return pathOf(status.redirectTo) || PRODUCT_PATH;
        }
    }

    check(null, { 'admitted before ADMISSION_TIMEOUT': () => false });

    return null;
}

function journey(number) {
    const email = USER_EMAIL.replace('{n}', String(number));
    let res;

    group('01 guest landing', () => {
        res = get('/', 'landing');
        check(res, { 'landing page 200': (r) => r.status === 200 });

        if (res.headers['X-Page-Cache'] === 'hit') {
            pageCacheHits.add(1, { step: 'landing' });
        }
    });
    think();

    group('02 event page', () => {
        res = get(`/events/${EVENT_SLUG}`, 'event_page');
        check(res, { 'event page 200': (r) => r.status === 200 });

        if (res.headers['X-Page-Cache'] === 'hit') {
            pageCacheHits.add(1, { step: 'event_page' });
        }
    });
    think();

    let next = null;
    group('03 shop through the waiting room', () => {
        next = passWaitingRoom();
    });

    if (next === null) {
        abandon('waiting_room');

        return;
    }

    let variantId = null;
    group('04 shop, admitted', () => {
        res = get(next.startsWith('/shop') ? next : PRODUCT_PATH, 'shop_admitted');
        const props = inertiaProps(res);
        const variant = props && props.product && Array.isArray(props.product.variants) ? props.product.variants[0] : null;
        variantId = variant ? variant.id : null;
        check(res, { 'admitted shop page carries a variant': () => res.status === 200 && variantId !== null });
    });

    if (variantId === null) {
        abandon('shop');

        return;
    }

    think();

    let signedIn = false;
    group('05 sign in', () => {
        get('/login', 'login_page');
        res = post('/login', form({ email, password: USER_PASSWORD }), 'login', FORM);
        const location = locationOf(res);
        signedIn = check(res, { 'signed in': (r) => r.status === 302 && location !== null && !location.startsWith('/login') });
    });

    if (!signedIn) {
        abandon('login');

        return;
    }

    think();

    group('06 ticket', () => {
        res = get(REGISTER_PATH, 'ticket_form');

        if (agreeIfAsked(res, 'ticket_form')) {
            res = get(REGISTER_PATH, 'ticket_form');
        }

        check(res, { 'ticket form 200': (r) => r.status === 200 });
        think();

        res = post(REGISTER_PATH, form({ organizationName: '', quantity: 1, acceptedLegalTexts: 1 }), 'ticket_submit', FORM);
        const location = locationOf(res) || '';
        // An exhausted quota puts the submission on the waitlist and lands
        // on the event page (D-REG-12): sold out, not an error. Back to the
        // form itself is a refused submission, which is one.
        const waitlisted = location.startsWith(`/events/${EVENT_SLUG}`);
        check(res, { 'ticket in the cart or on the waitlist': (r) => r.status === 302 && (location.startsWith('/cart') || waitlisted) });

        if (waitlisted) {
            ticketsWaitlisted.add(1);
        }
    });
    think();

    group('07 add the shirt', () => {
        res = post('/cart/lines', form({ variantId, quantity: 1 }), 'add_to_cart', FORM);
        check(res, { 'add to cart answered': (r) => r.status === 302 });
    });

    let account = null;
    let hasProduct = false;
    group('08 cart', () => {
        res = get('/cart', 'cart');

        if (agreeIfAsked(res, 'cart')) {
            res = get('/cart', 'cart');
        }

        const props = inertiaProps(res);
        const cart = props && props.cart ? props.cart : null;
        const lines = cart && Array.isArray(cart.lines) ? cart.lines : [];
        hasProduct = lines.some((line) => line.kind === 'product');
        account = cart && Array.isArray(cart.accounts) ? cart.accounts.find((offered) => offered.provider === ACCOUNT_PROVIDER) || null : null;

        check(res, { 'cart 200': (r) => r.status === 200 });

        if (lines.length > 0) {
            check(null, { [`cart offers the ${ACCOUNT_PROVIDER} account`]: () => account !== null });
        }
    });

    if (!hasProduct) {
        // AddProductToCart refused: the stock is gone.
        stockSoldOut.add(1);
    }

    if (account === null) {
        // Nothing in the cart (ticket waitlisted and shirt sold out), or no
        // account to pay with — either way there is no checkout to start.
        abandon(hasProduct ? 'no_account' : 'nothing_to_buy');

        return;
    }

    think();

    group('09 checkout', () => {
        res = post(
            '/cart/choose',
            form({ account: account.id, billingAddressLine: 'Teststraße 1', billingPostalCode: '12345', billingCity: 'Teststadt', billingCountryCode: 'DE' }),
            'choose_payment',
            FORM,
        );
        check(res, { 'payment chosen': (r) => r.status === 302 });

        res = get('/cart/confirm', 'confirm');

        if (agreeIfAsked(res, 'confirm')) {
            res = get('/cart/confirm', 'confirm');
        }

        check(res, { 'confirmation page 200': (r) => r.status === 200 });
        think();

        res = post('/cart/checkout', form({ account: account.id, accept_terms: 1 }), 'checkout_start', FORM);
        const location = locationOf(res) || '';
        const started = check(res, { 'checkout started': (r) => r.status === 302 && !location.startsWith('/cart') });

        if (started) {
            checkoutsStarted.add(1);
        }
    });
}

let journeysDone = 0;

export default function () {
    if (journeysDone >= JOURNEYS_PER_VU) {
        // Done buying; stay out of the way until the scenario ends.
        sleep(30);

        return;
    }

    const block = Math.ceil(TARGET_VUS / SHARDS) * JOURNEYS_PER_VU;
    const number = SHARD_INDEX * block + (exec.vu.idInInstance - 1) * JOURNEYS_PER_VU + journeysDone + 1;
    journeysDone++;

    journey(number);
}

function metricValues(data, name) {
    return data.metrics[name] ? data.metrics[name].values : null;
}

function round(value) {
    return typeof value === 'number' ? Math.round(value * 10) / 10 : null;
}

export function handleSummary(data) {
    const steps = {};

    for (const step of STEPS) {
        const values = metricValues(data, `http_req_duration{step:${step}}`);

        if (values && values.count > 0) {
            steps[step] = {
                count: values.count,
                p50: round(values.med),
                p95: round(values['p(95)']),
                p99: round(values['p(99)']),
                max: round(values.max),
            };
        }
    }

    const counter = (name) => (metricValues(data, name) ? metricValues(data, name).count : 0);
    const thresholds = {};

    for (const [name, metric] of Object.entries(data.metrics)) {
        if (metric.thresholds) {
            for (const [expression, result] of Object.entries(metric.thresholds)) {
                if (!expression.endsWith('>=0')) {
                    thresholds[`${name} ${expression}`] = result.ok;
                }
            }
        }
    }

    const reqs = metricValues(data, 'http_reqs');
    const failed = metricValues(data, 'http_req_failed');
    const checks = metricValues(data, 'checks');
    const wait = metricValues(data, 'waiting_room_wait');

    const summary = {
        tier: TIER,
        targetVus: TARGET_VUS,
        shard: SHARD_INDEX,
        shards: SHARDS,
        baseUrl: BASE_URL,
        accountProvider: ACCOUNT_PROVIDER,
        generatedAt: new Date().toISOString(),
        testRunDurationMs: data.state ? data.state.testRunDurationMs : null,
        requests: reqs ? { count: reqs.count, rate: round(reqs.rate) } : null,
        httpReqFailedRate: failed ? failed.rate : null,
        checksRate: checks ? checks.rate : null,
        serverErrors: counter('server_errors'),
        admitted: counter('admitted'),
        waitingRoomRefused: counter('waiting_room_refused'),
        waitingRoomWaitMs: wait && wait.count > 0 ? { p50: round(wait.med), p95: round(wait['p(95)']), max: round(wait.max) } : null,
        consentDetours: counter('consent_detours'),
        ticketsWaitlisted: counter('tickets_waitlisted'),
        stockSoldOut: counter('stock_sold_out'),
        checkoutsStarted: counter('checkouts_started'),
        journeysAbandoned: counter('journeys_abandoned'),
        pageCacheHits: counter('page_cache_hits'),
        steps,
        thresholds,
        passed: Object.values(thresholds).every(Boolean),
    };

    // One line with a fixed prefix, so `kubectl logs` of every shard can be
    // grepped out of k6's own output and merged (README.md).
    const output = { stdout: `K6_SUMMARY ${JSON.stringify(summary)}\n` };

    if (SUMMARY_FILE) {
        output[SUMMARY_FILE] = JSON.stringify({ ...data, loadTestSummary: summary }, null, 2);
    }

    return output;
}
