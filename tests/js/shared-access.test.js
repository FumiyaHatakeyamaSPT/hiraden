import test from "node:test";
import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import vm from "node:vm";
import { offlineEntry } from "../../public/offline-report.js";

const source = async (name) => readFile(new URL("../../public/" + name, import.meta.url), "utf8");
const deviceSource = (await source("device.js")).replace(/^import .*;$/gm, "").replace(/^export /gm, "");
const appSource = (await source("app.js")).replace(/^import .*;$/gm, "").split("start().catch(")[0];
const scope = "recipient/user";
const other = "owner/user";
const site = (id, role = "editor") => ({ id, role, version: 1, name: id, settings: {} });
const shared = site("shared");
const retained = site("retained", "manager");
const report = (id, customer_id, version = 0) => ({ id, customer_id, version, kind: "monthly", fields: { reading: "0.10" } });

// The app uses one IndexedDB store. Execute its requests, including requests scheduled
// by success handlers, in transaction order against isolated synthetic rows.
function memoryDatabase() {
    const rows = new Map();
    let tail = Promise.resolve();
    const db = {
        transaction() {
            const requests = [];
            const request = (operation) => {
                const result = {};
                requests.push(() => {
                    result.result = structuredClone(operation());
                    result.onsuccess?.();
                });
                return result;
            };
            const store = {
                get: (key) => request(() => rows.get(JSON.stringify(key))),
                put: (row) => request(() => { rows.set(JSON.stringify([row.scope, row.key]), structuredClone(row)); }),
                delete: (key) => request(() => rows.delete(JSON.stringify(key))),
                index: () => ({ getAll: (account) => request(() => [...rows.values()].filter((r) => r.scope === account)) }),
            };
            const tx = { objectStore: () => store };
            tail = tail.then(() => {
                for (const perform of requests) perform();
                tx.oncomplete();
            });
            return tx;
        },
    };
    return { open: () => {
        const open = { result: db };
        queueMicrotask(() => open.onsuccess());
        return open;
    } };
}

async function workspace() {
    const storage = new Map();
    const localStorage = {
        getItem: (k) => storage.get(k) ?? null,
        setItem: (k, v) => storage.set(k, v),
        removeItem: (k) => storage.delete(k),
    };
    const device = vm.runInNewContext(deviceSource +
        "\n;({ read, put, drop, entries, reconcileAccess, activate, activeScope })",
        { indexedDB: memoryDatabase(), localStorage, offlineEntry });
    const bundle = (c) => ({ customer: c, reports: [report(c.id + "-report", c.id, 1)] });
    for (const account of [scope, other]) {
        for (const c of [shared, retained]) {
            await device.put(account, "bundle:" + c.id, bundle(c));
            await device.put(account, "customer:" + c.id, { ...c, dirty: true });
            await device.put(account, "draft:" + c.id + "-new", report(c.id + "-new", c.id));
            await device.put(account, "saved:" + c.id + "-new", { customer_id: c.id, at: "saved time" });
        }
        await device.put(account, "inventory", [shared, retained]);
        await device.put(account, "identity", { user: { id: "user" } });
    }
    await device.put(scope, "customer:local", { ...site("local", "manager"), localOnly: true, version: 0 });
    await device.put(scope, "draft:local-new", report("local-new", "local"));
    await device.put(scope, "saved:local-new", { customer_id: "local", at: "local time" });
    const contents = async (account) => Object.fromEntries((await device.entries(account)).map((r) => [r.key, r.value]));
    return { device, contents, localStorage };
}

function app({ device, localStorage }, route, handle) {
    const events = new Map();
    const interval = new Map();
    const location = { hash: route };
    const renders = [];
    const requests = [];
    const dialog = { open: true, close() { this.open = false; }, replaceChildren() {} };
    const main = { replaceChildren() {}, querySelector: () => null };
    const root = { querySelector: (s) => s === "#content" ? main : null };
    const document = {
        visibilityState: "visible",
        querySelector: (s) => ({ "#app": root, "#dialog": dialog, "#notice": { classList: { toggle() {} } } })[s],
        addEventListener: (name, fn) => events.set(name, fn),
    };
    const navigator = { onLine: true };
    const api = vm.runInNewContext(appSource + `
        render = async (cached) => renders.push({ hash: location.hash, cached });
        scope = "recipient/user"; user = { id: "user" }; device.activate(scope);
        ;({ bundle, identify, refresh, updateOpenView, checkPermissions })
    `, {
        device, localStorage, document, navigator, location, renders, URLSearchParams, structuredClone,
        history: { replaceState: (_a, _b, hash) => { location.hash = hash; } },
        window: { addEventListener: (name, fn) => events.set(name, fn), matchMedia: () => ({ addEventListener() {} }) },
        sessionStorage: { setItem() {} }, setInterval: (fn, ms) => interval.set(ms, fn),
        setTimeout() {}, clearTimeout() {}, resetOffice() {},
        fetch: async (path, options) => {
            requests.push({ path, options });
            const [status, value] = await handle(path);
            return { ok: status >= 200 && status < 300, status, json: async () => value };
        },
    });
    return { api, location, events, interval, renders, requests, navigator, dialog };
}

function checkRemaining(before, after) {
    for (const [key, value] of Object.entries(before)) {
        if (key.includes(":shared")) assert.equal(after[key], undefined, key);
        else if (key !== "inventory" && key !== "accessRevision") assert.deepEqual(after[key], value, key);
    }
    assert.deepEqual(Array.from(after.inventory, (c) => c.id), ["retained"]);
}

test("authenticated startup on another customer's report purges only the revoked site and keeps unsent work", async () => {
    const ws = await workspace();
    const before = await ws.contents(scope);
    const owner = await ws.contents(other);
    const route = "#/report/retained/retained-new/monthly/new";
    const t = app(ws, route, (path) => path === "/api/customers" ? [200, { customers: [retained] }]
        : [200, { sites: { retained: { role: "manager", ids: ["retained-report"] } } }]);
    await t.api.identify({ user: { company_id: "recipient", id: "user" }, expires: 12345 });
    const after = await ws.contents(scope);
    checkRemaining({ ...before, identity: after.identity }, after);
    assert.deepEqual(await ws.contents(other), owner);
    assert.equal(t.location.hash, route);
    assert.equal(t.renders.length, 0);
    assert(t.requests.some((r) => r.path.startsWith("/api/access?")));
    assert(t.requests.every((r) => (r.options.method ?? "GET") === "GET" &&
        r.options.headers["X-Inspection-Account"] === scope));
});

test("a denied detail purges its drafts even when no customer list can be downloaded", async () => {
    const ws = await workspace();
    const before = await ws.contents(scope);
    const t = app(ws, "#/report/shared/shared-new/monthly/new", (path) => {
        if (path === "/api/customers/shared") return [404, { message: "権限がありません" }];
        throw new TypeError("network unavailable");
    });
    await assert.rejects(t.api.bundle("shared"), { status: 404 });
    checkRemaining(before, await ws.contents(scope));
    assert.equal(t.location.hash, "#/customers");
    assert.equal(t.dialog.open, false);
    assert(t.renders.some((r) => r.hash === "#/customers" && r.cached));
    assert.equal(t.requests.length, 1);
    t.navigator.onLine = false;
    await assert.rejects(t.api.bundle("shared"), /保存されていません/);
    assert.equal((await t.api.bundle("retained")).customer.id, "retained");
});

test("permission changes during reconnect invalidate the targeted batch and reject delayed list and editor writes", async () => {
    const ws = await workspace();
    const t = app(ws, "#/customer/shared", (path) => path === "/api/customers" ? [200, { customers: [shared, retained] }]
        : [200, { sites: { retained: { role: "manager", ids: ["retained-report"] } } }]);
    await t.events.get("online")();
    checkRemaining({ "draft:shared-new": {}, "saved:shared-new": {} }, await ws.contents(scope));
    assert.equal(t.location.hash, "#/customers");
    assert.equal((await ws.device.reconcileAccess(scope, { customers: [shared, retained], revision: 0 })).applied, false);
    for (const [key, value] of [
        ["draft:shared-new", report("shared-new", "shared")],
        ["saved:shared-new", { customer_id: "shared", at: "late" }],
        ["customer:shared", shared],
        ["bundle:shared", { customer: shared, reports: [] }],
    ]) assert.equal(await ws.device.put(scope, key, value), false, key);
    assert.equal(await ws.device.put(scope, "draft:retained-new", report("retained-new", "retained")), true);
    await ws.device.reconcileAccess(scope, { customers: [shared, retained] });
    assert.equal(await ws.device.read(scope, "draft:shared-new"), undefined);
    assert.equal(await ws.device.put(scope, "draft:fresh", report("fresh", "shared")), true);
});

test("an expired session, transport errors and invalid lists provide no evidence for deletion", async () => {
    const ws = await workspace();
    const before = await ws.contents(scope);
    const replies = [() => [401, {}], () => [503, {}], () => { throw new TypeError("offline"); },
        () => [200, { customers: [{}] }]];
    const t = app(ws, "#/report/shared/shared-new/monthly/new", () => replies.shift()());
    for (let i = 0; i < 4; i++) await t.api.checkPermissions();
    assert.deepEqual(await ws.contents(scope), before);
    assert.equal(t.renders.length, 0);
});

test("a response for a previous account cannot delete the next account's workspace", async () => {
    const ws = await workspace();
    const previous = await ws.contents(scope);
    const next = await ws.contents(other);
    const t = app(ws, "#/customer/shared", () => {
        ws.device.activate(other);
        return [200, { customers: [] }];
    });
    await t.api.checkPermissions();
    assert.deepEqual(await ws.contents(scope), previous);
    assert.deepEqual(await ws.contents(other), next);
    assert.equal(t.renders.length, 0);
});

test("an empty authoritative list cleans inventory-only sites and orphan drafts while preserving a local-only family", async () => {
    const ws = await workspace();
    await ws.device.drop(scope, "bundle:shared");
    const before = await ws.contents(scope);
    const t = app(ws, "#/new/local", () => [200, { customers: [] }]);
    await t.api.checkPermissions();
    const after = await ws.contents(scope);
    assert.deepEqual(Object.keys(after).sort(), ["accessRevision", "customer:local", "draft:local-new", "identity",
        "inventory", "saved:local-new"].sort());
    for (const key of ["customer:local", "draft:local-new", "identity", "saved:local-new"])
        assert.deepEqual(after[key], before[key]);
    assert.equal(after.inventory.length, 0);
    assert.equal(t.renders.length, 0);
});

test("direct denial before the first inventory keeps the other cached site writable", async () => {
    const ws = await workspace();
    await ws.device.drop(scope, "inventory");
    const before = await ws.contents(scope);
    const t = app(ws, "#/customers", () => [404, { message: "閲覧権限がありません" }]);
    await assert.rejects(t.api.bundle("shared"), { status: 404 });
    checkRemaining(before, await ws.contents(scope));
    assert.equal(await ws.device.put(scope, "draft:retained-new", report("retained-new", "retained")), true);
});

test("opening an authorized customer preserves its unsent report and its explicit save time", async () => {
    const ws = await workspace();
    const before = await ws.contents(scope);
    const t = app(ws, "#/customer/retained", () => [200, { customer: retained, reports: [] }]);
    const detail = await t.api.bundle("retained");
    assert.equal(detail.customer.id, retained.id);
    const after = await ws.contents(scope);
    for (const key of ["draft:retained-new", "saved:retained-new", "customer:retained", "bundle:shared", "draft:shared-new"])
        assert.deepEqual(after[key], before[key]);
    assert.equal(after["bundle:retained"].reports.length, 0);
});

test("financial drafts persist only for an owned writable customer and are removed with loss of access", async () => {
    const ws = await workspace();
    const owned = { ...retained, owned: true };
    await ws.device.reconcileAccess(scope, { customers: [shared, owned] });
    const receipt = { ...report("receipt", owned.id, 1), kind: "receipt", fields: { common_subject: "synthetic" },
        snapshot: { settings: { billing: { notForCache: "synthetic" } } } };
    assert.equal(await ws.device.put(scope, "draft:receipt", receipt), true);
    assert.equal(await ws.device.put(scope, "draft:foreign", { ...receipt, customer_id: shared.id }), false);
    await ws.device.reconcileAccess(scope, { sites: new Map([[owned.id, { role: "manager", ids: [], financial_ids: ["receipt"] }]]) });
    let stored = await ws.device.read(scope, "draft:receipt");
    assert.equal(stored.fields.common_subject, "synthetic");
    assert.equal(stored.snapshot, undefined);
    await ws.device.reconcileAccess(scope, { sites: new Map([[owned.id, { role: "manager", ids: [], financial_ids: [] }]]) });
    assert.equal(await ws.device.read(scope, "draft:receipt"), undefined);
    assert.equal(await ws.device.put(scope, "draft:receipt", receipt), true);
    await ws.device.reconcileAccess(scope, { customers: [shared, { ...owned, role: "viewer" }] });
    assert.equal(await ws.device.read(scope, "draft:receipt"), undefined);
});
