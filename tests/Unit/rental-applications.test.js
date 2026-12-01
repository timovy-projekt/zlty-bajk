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
            payment: { amount: '30.00', currency: 'EUR', paid: false },
        },
    };

    assert.equal(list.statusLabel('submitted'), 'Nová');
    assert.equal(list.customerLabel(application), 'Ján Novák');
    assert.equal(list.bikeLabel(application), 'B-001 (City Bike)');
    assert.equal(list.paymentLabel(application), '30.00 EUR · Neuhradené');
    assert.match(list.termLabel(application), /2026.*–.*2027/);
    assert.equal(list.termLabel(application).includes(':'), false);
    assert.equal(list.formatDate(application.rental.starts_at).includes(':'), true);
    assert.equal(list.formatDate(application.rental.starts_at, false).includes(':'), false);
    assert.equal(list.formatDate(null), 'Neuvedené');
    assert.equal(list.formatDate('invalid-date'), 'Neplatný dátum');
});
