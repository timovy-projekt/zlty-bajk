import assert from 'node:assert/strict';
import test from 'node:test';
import rentalApplications from '../../resources/js/rental-applications.js';

const endpoint = 'https://example.test/api/v1/admin/rental-applications';
const response = (data, meta) => ({
    ok: true,
    json: async () => ({ data, meta }),
});

test('loads new applications and supports filtering and pagination', async (t) => {
    const calls = [];
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        calls.push({ url, options });
        return response([{ id: calls.length }], { total: 25, current_page: calls.length, last_page: 3 });
    });

    const list = rentalApplications(endpoint);
    await list.load();
    assert.equal(calls[0].url.searchParams.get('status'), 'submitted');
    assert.equal(calls[0].url.searchParams.get('per_page'), '10');
    assert.equal(calls[0].options.credentials, 'same-origin');
    assert.equal(list.meta.total, 25);

    list.status = '';
    list.perPage = 20;
    await list.load(2);
    assert.equal(calls[1].url.searchParams.has('status'), false);
    assert.equal(calls[1].url.searchParams.get('page'), '2');
    assert.equal(calls[1].url.searchParams.get('per_page'), '20');
    assert.deepEqual(list.applications, [{ id: 2 }]);
});

test('shows access and malformed-response errors rather than an empty success state', async (t) => {
    const fetchMock = t.mock.method(globalThis, 'fetch', async () => ({ ok: false, status: 403 }));
    const list = rentalApplications(endpoint);

    await list.load();
    assert.match(list.error, /oprávnenie/);
    assert.equal(list.meta, null);
    assert.equal(list.loading, false);

    fetchMock.mock.mockImplementation(async () => response([], {}));
    await list.load();
    assert.match(list.error, /neplatné údaje/);
    assert.equal(list.meta, null);
});

test('ignores a previous request that finishes after the new filter', async (t) => {
    let finishFirst;
    const first = new Promise((resolve) => { finishFirst = resolve; });
    const fetchMock = t.mock.method(globalThis, 'fetch', () => first);
    const list = rentalApplications(endpoint);
    const oldRequest = list.load();

    fetchMock.mock.mockImplementation(async () => response([{ id: 2 }], { total: 1, current_page: 1, last_page: 1 }));
    list.status = 'approved';
    await list.load();
    finishFirst(response([{ id: 1 }], { total: 1, current_page: 1, last_page: 1 }));
    await oldRequest;

    assert.deepEqual(list.applications, [{ id: 2 }]);
    assert.equal(list.status, 'approved');
    assert.equal(list.loading, false);
});

test('shared application lists support pagination and missing rental details', () => {
    const list = rentalApplications(endpoint);

    assert.equal(list.currentPage, 1);
    assert.equal(list.lastPage, 1);
    assert.equal(list.total, 0);
    assert.equal(list.bikeLabel({ id: 1 }), '—');
    assert.equal(list.termLabel({ id: 1 }), '—');
    assert.equal(list.paymentLabel({ id: 1 }), '—');
    assert.equal(list.customerLabel({ id: 1 }), '—');

    list.meta = { current_page: 2, last_page: 3, total: 25 };

    assert.equal(list.currentPage, 2);
    assert.equal(list.lastPage, 3);
    assert.equal(list.total, 25);
});

test('resetting filters reloads all statuses on the first page', async (t) => {
    let requestedUrl;
    t.mock.method(globalThis, 'fetch', async (url) => {
        requestedUrl = url;

        return response([], { total: 0, current_page: 1, last_page: 1 });
    });
    const list = rentalApplications(endpoint);
    list.status = 'approved';
    list.perPage = 50;
    list.meta = { total: 100, current_page: 2, last_page: 2 };

    await list.resetFilters();

    assert.equal(requestedUrl.searchParams.has('status'), false);
    assert.equal(requestedUrl.searchParams.get('per_page'), '20');
    assert.equal(requestedUrl.searchParams.get('page'), '1');
    assert.equal(list.status, '');
    assert.equal(list.perPage, 20);
    assert.equal(list.currentPage, 1);
});

test('admin and shared views can format status, dates and optional rental information', () => {
    const list = rentalApplications(endpoint);
    const application = {
        customer: { first_name: 'Ján', last_name: 'Novák' },
        rental: {
            starts_at: '2026-12-01T10:15:00Z',
            ends_at: '2027-12-01T10:15:00Z',
            bike: { inventory_number: 'B-001', model: 'City Bike' },
            payment_requests: [{ type: 'rental_fee', amount: '30.00', currency: 'EUR', status: 'issued', paid_amount: '0.00', paid: false }],
        },
    };

    assert.equal(list.statusLabel('submitted'), 'Nová');
    assert.equal(list.customerLabel(application), 'Ján Novák');
    assert.equal(list.bikeLabel(application), 'B-001 (City Bike)');
    assert.equal(list.paymentLabel(application), 'Nájomné: 30.00 EUR · Neuhradené');
    assert.match(list.termLabel(application), /2026.*–.*2027/);
    assert.equal(list.termLabel(application).includes(':'), false);
    assert.equal(list.formatDate(application.rental.starts_at).includes(':'), true);
    assert.equal(list.formatDate(application.rental.starts_at, false).includes(':'), false);
    assert.equal(list.formatDate(null), 'Neuvedené');
    assert.equal(list.formatDate('invalid-date'), 'Neplatný dátum');
});

test('requested dates and bike type are readable before a rental exists', () => {
    const list = rentalApplications(endpoint);
    const application = { start_date: '2026-12-02', end_date: '2027-12-02', bike_type: 'junior', rental: null };

    assert.match(list.requestedTermLabel(application), /2\.\s*12\.\s*2026\s*–\s*2\.\s*12\.\s*2027/);
    assert.equal(list.requestedTermLabel(application).includes(':'), false);
    assert.equal(list.requestedBikeTypeLabel(application), 'Juniorský');
    assert.equal(list.termLabel(application), '—');
    assert.equal(list.bikeLabel(application), '—');
});

test('requested bike type labels cover all current categories and unknown values', () => {
    const list = rentalApplications(endpoint);

    for (const [bike_type, label] of [['standard', 'Štandardný'], ['junior', 'Juniorský'], ['senior', 'Seniorský']]) {
        assert.equal(list.requestedBikeTypeLabel({ bike_type }), label);
    }

    assert.equal(list.requestedBikeTypeLabel({ bike_type: 'electric' }), 'Neznámy typ');
});

test('missing requested details stay unspecified even when a rental has dates', () => {
    const list = rentalApplications(endpoint);
    const application = {
        start_date: null,
        end_date: null,
        bike_type: null,
        rental: { starts_at: '2026-12-03T10:00:00Z', ends_at: '2027-12-03T10:00:00Z' },
    };

    assert.equal(list.requestedTermLabel(application), 'Neuvedené');
    assert.equal(list.requestedBikeTypeLabel(application), 'Neuvedené');
    assert.equal(list.requestedTermLabel({}), 'Neuvedené');
    assert.equal(list.requestedBikeTypeLabel({}), 'Neuvedené');
    assert.match(list.termLabel(application), /2026.*–.*2027/);

    application.start_date = '2026-12-02';
    assert.match(list.requestedTermLabel(application), /2\.\s*12\.\s*2026\s*–\s*Neuvedené/);
});

test('requested dates and actual rental dates are not mixed', () => {
    const list = rentalApplications(endpoint);
    const application = {
        start_date: '2026-12-02', end_date: '2027-12-02', bike_type: 'senior',
        rental: { starts_at: '2026-12-03T10:00:00Z', ends_at: '2027-12-03T10:00:00Z' },
    };

    assert.match(list.requestedTermLabel(application), /2\.\s*12\.\s*2026\s*–\s*2\.\s*12\.\s*2027/);
    assert.match(list.termLabel(application), /3\.\s*12\.\s*2026\s*–\s*3\.\s*12\.\s*2027/);
});

test('date-only values retain their calendar day in a timezone behind UTC', () => {
    const originalTimezone = process.env.TZ;
    process.env.TZ = 'America/Los_Angeles';

    try {
        const list = rentalApplications(endpoint);

        assert.match(list.formatDate('2026-12-02', false), /^2\.\s*12\.\s*2026$/);
        assert.match(list.formatDate('2026-12-02T03:00:00Z', false), /^1\.\s*12\.\s*2026$/);
        assert.match(list.requestedTermLabel({ start_date: '2026-12-02', end_date: '2027-12-02' }), /2\.\s*12\.\s*2026\s*–\s*2\.\s*12\.\s*2027/);
    } finally {
        if (originalTimezone === undefined) {
            delete process.env.TZ;
        } else {
            process.env.TZ = originalTimezone;
        }
    }
});

test('payment labels show every request including partial and cancelled payments and preserve variable symbols', () => {
    const list = rentalApplications(endpoint);
    const application = {
        rental: {
            payment_requests: [
                { type: 'deposit', amount: '50.00', currency: 'EUR', status: 'issued', paid_amount: '50.00', paid: true, payment_reference: '0000000123' },
                { type: 'rental_fee', amount: '15.00', currency: 'EUR', status: 'issued', paid_amount: '5.00', paid: false, payment_reference: '0000000124' },
                { type: 'damage_fee', amount: '10.00', currency: 'EUR', status: 'cancelled', paid_amount: '0.00', paid: false, payment_reference: '0000000125' },
            ],
        },
    };

    assert.equal(list.paymentLabel(application), 'Zábezpeka: 50.00 EUR · Uhradené; Nájomné: 15.00 EUR · Čiastočne uhradené (5.00 EUR); Náhrada škody: 10.00 EUR · Zrušený predpis');
    assert.equal(list.paymentReferenceLabel(application), '0000000123, 0000000124');
    assert.equal(list.paymentLabel({ rental: { payment_requests: [] } }), '—');
    assert.equal(list.paymentReferenceLabel({ rental: null }), '—');
});

test('rejects an application with csrf protection and reloads the filtered list', async (t) => {
    const application = { id: 7, actions: { reject: `${endpoint}/7/reject` } };
    const calls = [];
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        calls.push({ url, options });

        return options.method === 'PATCH'
            ? { ok: true, json: async () => ({ data: { id: 7, status: 'rejected' } }) }
            : response([], { total: 0, current_page: 1, last_page: 1 });
    });
    const list = rentalApplications(endpoint);

    await list.reject(application, 'test-csrf');

    assert.equal(calls[0].url, application.actions.reject);
    assert.equal(calls[0].options.method, 'PATCH');
    assert.equal(calls[0].options.headers['X-CSRF-TOKEN'], 'test-csrf');
    assert.equal(calls[0].options.credentials, 'same-origin');
    assert.equal(calls[1].url.searchParams.get('status'), 'submitted');
    assert.match(list.reviewMessage, /7.*zamietnutá/);
    assert.equal(list.reviewError, '');
    assert.equal(list.reviewingId, null);
    assert.deepEqual(list.applications, []);
});

test('approves with csrf protection and requires a reserved rental with an assigned bicycle', async (t) => {
    const application = { id: 7, actions: { approve: `${endpoint}/7/approve`, reject: `${endpoint}/7/reject` } };
    const calls = [];
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        calls.push({ url, options });

        if (options.method === 'PATCH') {
            return {
                ok: true,
                json: async () => ({ data: url === application.actions.approve
                    ? { id: 7, status: 'approved', rental: { id: 70, status: 'reserved', bike: { id: 3 } } }
                    : { id: 7, status: 'rejected' } }),
            };
        }

        return response([], { total: 0, current_page: 1, last_page: 1 });
    });
    const list = rentalApplications(endpoint);

    await list.approve(application, 'approval-csrf');

    assert.equal(calls[0].url, application.actions.approve);
    assert.equal(calls[0].options.method, 'PATCH');
    assert.equal(calls[0].options.headers['X-CSRF-TOKEN'], 'approval-csrf');
    assert.equal(calls[0].options.credentials, 'same-origin');
    assert.deepEqual(JSON.parse(calls[0].options.body), {});
    assert.equal(calls[1].url.searchParams.get('status'), 'submitted');
    assert.match(list.reviewMessage, /7.*schválená/);
    assert.equal(list.reviewError, '');
    assert.equal(list.reviewingId, null);
    assert.deepEqual(list.applications, []);
});

test('approve and reject share the pending decision guard', async (t) => {
    let finish;
    const pending = new Promise((resolve) => { finish = resolve; });
    const fetchMock = t.mock.method(globalThis, 'fetch', () => pending);
    const application = { id: 7, actions: { approve: `${endpoint}/7/approve`, reject: `${endpoint}/7/reject` } };
    const list = rentalApplications(endpoint);
    const first = list.approve(application, 'test-csrf');

    await list.reject(application, 'test-csrf');
    await list.approve(application, 'test-csrf');
    assert.equal(fetchMock.mock.callCount(), 1);
    assert.equal(list.reviewingId, 7);

    finish({ ok: false, status: 403 });
    await first;
    assert.equal(list.reviewingId, null);
    assert.match(list.reviewError, /oprávnenie/);
});

test('a lost availability conflict keeps the request pending and displays the reason', async (t) => {
    t.mock.method(globalThis, 'fetch', async (url, options) => options.method === 'PATCH'
        ? { ok: false, status: 409, json: async () => ({ message: 'Pre zvolený typ a termín už nie je dostupný voľný bicykel.' }) }
        : response([{ id: 7, status: 'submitted' }], { total: 1, current_page: 1, last_page: 1 }));
    const list = rentalApplications(endpoint);

    await list.approve({ id: 7, actions: { approve: `${endpoint}/7/approve` } }, 'test-csrf');

    assert.match(list.reviewError, /nie je dostupný voľný bicykel/);
    assert.equal(list.reviewMessage, '');
    assert.equal(list.applications[0].status, 'submitted');
});

test('missing approval permission never submits and malformed successes do not claim approval', async (t) => {
    const fetchMock = t.mock.method(globalThis, 'fetch', async () => ({ ok: true, json: async () => ({ data: { id: 7, status: 'approved', rental: null } }) }));
    const list = rentalApplications(endpoint);

    await list.approve({ id: 7, actions: { approve: null } }, 'test-csrf');
    assert.equal(fetchMock.mock.callCount(), 0);
    await list.approve({ id: 7, actions: { approve: `${endpoint}/7/approve` } }, 'test-csrf');
    assert.equal(list.reviewMessage, '');
    assert.match(list.reviewError, /nepodarilo schváliť/);

    fetchMock.mock.mockImplementation(async () => ({ ok: false, status: 500, json: async () => ({ message: 'INTERNAL DATABASE DETAILS' }) }));
    await list.approve({ id: 7, actions: { approve: `${endpoint}/7/approve` } }, 'test-csrf');
    assert.equal(list.reviewMessage, '');
    assert.equal(list.reviewError.includes('INTERNAL'), false);
    assert.equal(list.reviewingId, null);
});

test('reject prevents another review while a request is pending', async (t) => {
    let finish;
    const pending = new Promise((resolve) => { finish = resolve; });
    const fetchMock = t.mock.method(globalThis, 'fetch', () => pending);
    const application = { id: 7, actions: { reject: `${endpoint}/7/reject` } };
    const list = rentalApplications(endpoint);

    const first = list.reject(application, 'test-csrf');
    await list.reject(application, 'test-csrf');

    assert.equal(fetchMock.mock.callCount(), 1);
    assert.equal(list.reviewingId, 7);

    finish({ ok: false, status: 403 });
    await first;

    assert.equal(list.reviewingId, null);
    assert.match(list.reviewError, /oprávnenie/);
});

test('review reports session expiry and never displays internal server errors', async (t) => {
    const fetchMock = t.mock.method(globalThis, 'fetch', async () => ({ ok: false, status: 419 }));
    const application = { id: 7, actions: { reject: `${endpoint}/7/reject` } };
    const list = rentalApplications(endpoint);
    list.applications = [application];

    await list.reject(application, 'expired-csrf');
    assert.match(list.reviewError, /Obnovte stránku/);
    assert.equal(list.reviewMessage, '');
    assert.deepEqual(list.applications, [application]);

    fetchMock.mock.mockImplementation(async () => ({ ok: false, status: 500, json: async () => ({ message: 'INTERNAL DATABASE DETAILS' }) }));
    await list.reject(application, 'test-csrf');
    assert.equal(list.reviewError.includes('INTERNAL'), false);
    assert.equal(list.reviewMessage, '');

    fetchMock.mock.mockImplementation(async () => { throw new TypeError('Network failure'); });
    await list.reject(application, 'test-csrf');
    assert.match(list.reviewError, /nepodarilo zamietnuť/);
    assert.equal(list.reviewingId, null);
});

test('conflicting reviews show the server message and refresh the current decision', async (t) => {
    const fetchMock = t.mock.method(globalThis, 'fetch', async (url, options) => options.method === 'PATCH'
        ? { ok: false, status: 409, json: async () => ({ message: 'Žiadosť už bola posúdená.' }) }
        : response([{ id: 7, status: 'rejected', actions: { reject: null } }], { total: 1, current_page: 1, last_page: 1 }));
    const list = rentalApplications(endpoint);
    list.status = '';

    await list.reject({ id: 7, actions: { reject: `${endpoint}/7/reject` } }, 'test-csrf');

    assert.equal(fetchMock.mock.callCount(), 2);
    assert.equal(list.reviewError, 'Žiadosť už bola posúdená.');
    assert.equal(list.reviewMessage, '');
    assert.equal(list.applications[0].status, 'rejected');
});

test('review returns to the last available page after the last row is removed', async (t) => {
    const pages = [];
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        if (options.method === 'PATCH') {
            return { ok: true, json: async () => ({ data: { id: 7, status: 'rejected' } }) };
        }

        const page = Number(url.searchParams.get('page'));
        pages.push(page);

        return response(page === 1 ? [{ id: 1 }] : [], { total: 10, current_page: page, last_page: 1 });
    });
    const list = rentalApplications(endpoint);
    list.meta = { total: 11, current_page: 2, last_page: 2 };

    await list.reject({ id: 7, actions: { reject: `${endpoint}/7/reject` } }, 'test-csrf');

    assert.deepEqual(pages, [2, 1]);
    assert.equal(list.currentPage, 1);
    assert.deepEqual(list.applications, [{ id: 1 }]);
});

test('missing action permissions and malformed success responses cannot report a rejection', async (t) => {
    const fetchMock = t.mock.method(globalThis, 'fetch', async () => ({ ok: true, json: async () => ({ data: { id: 8, status: 'rejected' } }) }));
    const list = rentalApplications(endpoint);

    await list.reject({ id: 7, actions: { reject: null } }, 'test-csrf');
    assert.equal(fetchMock.mock.callCount(), 0);

    await list.reject({ id: 7, actions: { reject: `${endpoint}/7/reject` } }, 'test-csrf');
    assert.equal(fetchMock.mock.callCount(), 1);
    assert.equal(list.reviewMessage, '');
    assert.match(list.reviewError, /nepodarilo zamietnuť/);
});
