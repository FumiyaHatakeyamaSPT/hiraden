import test from "node:test";
import assert from "node:assert/strict";
import vm from "node:vm";
import { readFile, access } from "node:fs/promises";
import { amount, total } from "../../public/money.js";
import { offlineEntry } from "../../public/offline-report.js";
import { profilePage } from "../../public/office.js";
import { customerForm, customerPage } from "../../public/editor.js";

test("authenticated start opens the role's menu while direct links still open their destinations", async () => {
    const source = await readFile(new URL("../../public/app.js", import.meta.url), "utf8");
    const main = {};
    const root = { querySelector: () => ({ addEventListener() {} }) };
    const document = {
        addEventListener() {},
        querySelector: (selector) => selector === "#content" ? main : root,
    };
    const location = { hash: "" };
    const visits = [];
    const context = vm.createContext({
        document, location, visits, device: {}, navigator: { onLine: false }, setInterval() {},
        window: { addEventListener() {}, matchMedia: () => ({ addEventListener() {} }) },
        reportPage: (_ctx, _main, id, doc, kind, mode) => visits.push([id, doc, kind, mode]),
    });
    vm.runInContext(source.replace(/^import .*;$/gm, "").split("start().catch(")[0], context);
    await vm.runInContext('user = { admin: false }; render()', context);
    assert.equal(document.title, "メニュー | 保安点検");
    assert.match(root.innerHTML, /href="#\/home" aria-current="page"/);
    assert.match(main.innerHTML, /href="#\/customers"/);
    assert.match(main.innerHTML, /href="#\/profile"/);
    assert.doesNotMatch(main.innerHTML + root.innerHTML, /href="#\/office"/);
    location.hash = "#/home";
    await vm.runInContext("user.admin = true; render()", context);
    assert.match(main.innerHTML, /href="#\/office"/);
    location.hash = "#/customers";
    await vm.runInContext('list = () => visits.push("customers"); render()', context);
    location.hash = "#/report/site/doc/monthly";
    await vm.runInContext("render()", context);
    location.hash += "/edit";
    await vm.runInContext("render()", context);
    assert.deepEqual(visits, ["customers", ["site", "doc", "monthly", undefined], ["site", "doc", "monthly", "edit"]]);
});

async function openCustomerScreen(main, hash, documentNodes, bindings = {}) {
    const source = await readFile(new URL("../../public/app.js", import.meta.url), "utf8");
    const location = { hash };
    const root = { querySelector: () => ({ addEventListener() {} }) };
    const context = vm.createContext({
        main, location, customerForm, customerPage, device: {}, navigator: { onLine: false },
        document: { addEventListener() {}, querySelector: (selector) =>
            selector === "#app" ? root : selector === "#content" ? main : documentNodes(selector) },
        window: { addEventListener() {}, matchMedia: () => ({ addEventListener() {} }) }, setInterval() {}, ...bindings,
    });
    vm.runInContext(source.replace(/^import .*;$/gm, "").split("start().catch(")[0], context);
    vm.runInContext('user = { admin: true }; scope = "test"; chrome = () => { main.innerHTML = ""; };', context);
    return { location, run: (code) => vm.runInContext(code, context), render: () => vm.runInContext("render(true)", context) };
}

test("customer overview shows the newest three per kind and kind-specific lists open older documents", async (t) => {
    const connection = { online: true };
    t.mock.getter(globalThis, "navigator", () => ({ onLine: connection.online }));
    const customer = { id: "site", name: "検証工場", owned: true, role: "manager" };
    const kinds = { monthly: "点検報告書", annual: "精密報告書", invoice: "請求書", receipt: "領収書" };
    const reports = Object.keys(kinds).flatMap((kind) => [2, 4, 7, 1, 5, 6, 3].map((number) => ({
        id: `${kind}-${number}`, kind, customer_id: "site", date: `2026-10-0${number}`,
        fields: { common_subject: `書類 ${number}`, lines: [] }, complete: true,
    })));
    const draft = { ...reports.find((report) => report.id === "monthly-1"), date: "2026-10-20", dirty: true };
    const main = { querySelectorAll: () => [], querySelector: () => null };
    const screen = await openCustomerScreen(main, "#/customer/site", () => null, {
        customer, reports, device: { read: async () => null, entries: async () => [{ key: "draft:monthly-1", value: draft }] },
    });
    screen.run("ctx.bundle = async () => ({ customer, reports });");
    const reportLinks = (kind) => [...main.innerHTML.matchAll(/href="#\/report\/site\/([^/]+)\/([^/"]+)"/g)]
        .filter(([, , type]) => type === kind).map(([, id]) => id);
    await screen.render();
    for (const kind of Object.keys(kinds)) {
        assert.deepEqual(reportLinks(kind), (kind === "monthly" ? [1, 7, 6] : [7, 6, 5])
            .map((number) => `${kind}-${number}`));
        assert.match(main.innerHTML, new RegExp(`href="#/customer/site/${kind}"`));
    }
    assert.match(main.innerHTML, /端末に一時保存/);

    for (const [kind, name] of Object.entries(kinds)) {
        screen.location.hash = `#/customer/site/${kind}`;
        await screen.render();
        assert.match(main.innerHTML, new RegExp(`<h1>${name}一覧</h1>`));
        assert.match(main.innerHTML, /href="#\/customer\/site">‹ 顧客情報/);
        assert.deepEqual(reportLinks(kind), (kind === "monthly" ? [1, 7, 6, 5, 4, 3, 2] : [7, 6, 5, 4, 3, 2, 1])
            .map((number) => `${kind}-${number}`));
        assert.equal((main.innerHTML.match(/href="#\/report\//g) || []).length, 7);
    }

    reports.splice(0, reports.length, ...reports.filter((report) => report.kind !== "annual" || /[1-3]$/.test(report.id)));
    screen.location.hash = "#/customer/site";
    await screen.render();
    assert.equal(reportLinks("annual").length, 3);
    assert.doesNotMatch(main.innerHTML, /href="#\/customer\/site\/annual"/);

    screen.location.hash = "#/customer/site/invoice";
    customer.owned = false;
    await screen.render();
    assert.match(main.innerHTML, /この書類一覧は利用できません/);
    assert.equal(reportLinks("invoice").length, 0);
    customer.owned = true;
    connection.online = false;
    await screen.render();
    assert.match(main.innerHTML, /この書類一覧は利用できません/);
    assert.equal(reportLinks("invoice").length, 0);
});

for (const kind of ["invoice", "receipt"]) {
    test(`${kind} tables show totals and registered PDF links for both customer views`, async (t) => {
        t.mock.getter(globalThis, "navigator", () => ({ onLine: true }));
        const customer = { id: "site", name: "検証工場", owned: true, role: "manager" };
        const document = (id, day, subject) => ({ id, kind, customer_id: "site", date: `2026-10-0${day}`,
            fields: { common_subject: subject, common_reference: "REF-001", lines: [{ quantity: 1, price: 1000 }] } });
        const reports = [document("plain", 2, "登録済み"), document("edited", 3, "登録時の件名"), document("older", 1, "過去の書類")];
        if (kind === "receipt") reports[0].copied = true;
        const drafts = [{ ...document("new", 4, "新規下書き"), dirty: true }, { ...document("edited", 3, "編集中"), dirty: true }]
            .map((value) => ({ key: `draft:${value.id}`, value }));
        const main = { querySelectorAll: () => [], querySelector: () => null };
        const screen = await openCustomerScreen(main, "#/customer/site", () => null, {
            customer, reports, device: { read: async () => null, entries: async () => drafts },
        });
        screen.run("ctx.bundle = async () => ({ customer, reports });");
        for (const path of ["#/customer/site", `#/customer/site/${kind}`]) {
            screen.location.hash = path;
            await screen.render();
            assert.match(main.innerHTML, /<th scope="col">件名<\/th><th scope="col">合計金額<\/th><th scope="col">PDF<\/th>/);
            assert.doesNotMatch(main.innerHTML, /日時|2026-10-0[1-4]|REF-001/);
            assert.match(main.innerHTML, new RegExp(`href="#/report/site/plain/${kind}"`));
            assert.match(main.innerHTML, kind === "receipt" ? /<td>1,100 円<\/td>/ : /<td>1,000 円<\/td>/);
            if (kind === "receipt") assert.match(main.innerHTML, /引継ぎ済み・閲覧専用/);
            assert.match(main.innerHTML, /href="\/api\/reports\/plain\/pdf\/main" target="_blank" rel="noopener"[^>]*>PDFを開く/);
            assert.match(main.innerHTML, /href="\/api\/reports\/edited\/pdf\/main"[^>]*>登録済みPDFを開く/);
            assert.match(main.innerHTML, /未登録/);
            assert.doesNotMatch(main.innerHTML, /\/api\/reports\/new\/pdf/);
        }
        assert.match(main.innerHTML, /href="\/api\/reports\/older\/pdf\/main"/);
    });
}

test("customer search ignores surrounding spaces while retaining filtering, page navigation and sort", async () => {
    const hits = Array.from({ length: 27 }, (_, i) => ({
        id: `site-${i + 1}`, name: `検索境界-${String(i + 1).padStart(2, "0")}`,
        owned: true, updated_at: new Date(Date.UTC(2026, 11, i + 1)).toISOString(),
    }));
    const inventory = [...hits, { id: "other", name: "別の工場", owned: true, updated_at: "2026-11-01" }];
    const nodes = new Map(["#new", "#sort", "[name=search]", "#result-count", "#results", "#prev", "#next"]
        .map((selector) => [selector, {}]));
    const main = { querySelector: (selector) => nodes.get(selector) ?? null };
    const screen = await openCustomerScreen(main, "#/customers", () => null, { device: {
        read: async () => inventory, entries: async () => [],
    } });
    await screen.render();
    const input = nodes.get("[name=search]");
    const count = () => nodes.get("#result-count").textContent;
    const results = () => nodes.get("#results").innerHTML;
    const search = (term) => { input.value = term; input.oninput(); };
    search("検索境界-26");
    assert.equal(count(), "28 件中 1 件");
    assert.match(results(), /c-site-26/);
    const single = results();
    for (const term of ["検索境界-26 ", " 検索境界-26", "　検索境界-26 "]) {
        search(term);
        assert.equal(results(), single);
        assert.equal(count(), "28 件中 1 件");
        assert.equal(input.value, term);
    }
    search("　 ");
    assert.equal(count(), "28 件");
    assert.match(results(), /1 \/ 2 ページ/);
    search("　未登録顧客 ");
    assert.equal(count(), "28 件中 0 件");
    assert.match(results(), /一致する顧客がありません/);

    search("　検索境界 ");
    assert.equal(count(), "28 件中 27 件");
    assert.match(results(), /1 \/ 2 ページ/);
    assert.match(results(), /c-site-1".*c-site-25"/s);
    assert.doesNotMatch(results(), /c-other|c-site-26/);
    nodes.get("#next").onclick();
    assert.match(results(), /c-site-26".*c-site-27".*2 \/ 2 ページ/s);
    nodes.get("#prev").onclick();
    assert.match(results(), /1 \/ 2 ページ/);
    const sort = nodes.get("#sort");
    sort.value = "recent";
    sort.onchange();
    assert.equal(count(), "28 件中 27 件");
    assert.match(results(), /c-site-27".*c-site-26"/s);
    assert.doesNotMatch(results(), /c-other/);
    search("");
    assert.equal(count(), "28 件");
});

test("customer form keeps its draft announcement inline on return and can still submit", async (t) => {
    t.mock.getter(globalThis, "navigator", () => ({ onLine: true }));
    t.mock.method(globalThis, "FormData", function () {
        return { get: (name) => name === "customerName" ? "検証用工場" : null, getAll: () => [] };
    });
    const site = { id: "site", name: "架空の工場", version: 1, settings: {}, owned: true, role: "manager" };
    const records = new Map();
    const writes = [];
    const nodes = new Map(["#add-equip", "#add-point", "#local", "[name=bill_addressee]"]
        .map((selector) => [selector, { dataset: {} }]));
    const form = { querySelector: (selector) => nodes.get(selector), querySelectorAll: () => [], reportValidity: () => true };
    const main = { isConnected: true, querySelector: (selector) => selector === "form" ? form : null, querySelectorAll: () => [] };
    const classes = new Set();
    const notice = { textContent: "", classList: { contains: (key) => classes.has(key),
        toggle: (key, on) => on ? classes.add(key) : classes.delete(key) } };
    const inline = { textContent: "" };
    let dismissNotice;
    const screen = await openCustomerScreen(main, "#/edit/site", (selector) => {
        if (selector === "#notice") return notice;
        if (selector === "#customer-form-notice" && main.innerHTML.includes('id="customer-form-notice"')) return inline;
        return null;
    }, {
        testSite: site, writes, setTimeout: (fn) => { dismissNotice = fn; }, clearTimeout() {},
        testCatalog: Object.fromEntries(["ground", "low", "high", "gr", "ocr", "lgr", "monitor"].map((key) => [key, { title: key }])),
        device: { activeScope: () => "test", read: async (_scope, key) => records.get(key),
            put: async (_scope, key, value) => records.set(key, value),
            drop: async (_scope, key) => records.delete(key), entries: async () => [] },
    });
    screen.run(`cachedCatalog = testCatalog; ctx.bundle = async () => ({ customer: testSite, reports: [] });
        ctx.refresh = async () => {}; ctx.api = async (...args) => { writes.push(args); return { customer: testSite }; };`);
    await screen.render();
    assert.match(main.innerHTML, /登録・更新<\/button><\/div><div id="customer-form-notice" aria-hidden="true"/);
    await nodes.get("#local").onclick();
    assert.equal(screen.location.hash, "/customer/site");
    assert.equal(records.get("customer:site").name, "検証用工場");
    assert.equal(writes.length, 0);
    assert.equal(notice.textContent, "顧客を端末に一時保存しました。");
    assert.equal(inline.textContent, notice.textContent);
    screen.location.hash = "#/customer/site";
    await screen.render();
    assert.match(main.innerHTML, /href="#\/edit\/site">顧客設定/);

    inline.textContent = "";
    screen.location.hash = "#/edit/site";
    await screen.render();
    assert.equal(inline.textContent, notice.textContent);
    assert.ok(classes.has("customer-draft-notice"));
    await form.onsubmit({ preventDefault() {} });
    assert.deepEqual(writes.map(([path, method, body]) => [path, method, body.name]), [["customers/site", "PUT", "検証用工場"]]);
    assert.equal(notice.textContent, "顧客を登録しました。");
    assert.equal(inline.textContent, "");
    assert.equal(classes.has("customer-draft-notice"), false);
    dismissNotice();
    assert.equal(notice.textContent, "");
});

test("both account roles see a read-only profile with separate login settings", async () => {
    const user = {
        id: 1, name: "テスト利用者", login_id: "test-id", email: "notify@example.test",
        profile: { business: "テスト事業者", affiliation: "テスト団体", fax: "legacy" },
    };
    for (const admin of [false, true]) {
        const main = { querySelector: () => ({}) };
        await profilePage({ user: { ...user, admin }, e: String }, main);
        assert.match(main.innerHTML, /<dd>テスト利用者<\/dd>.*<dd>test-id<\/dd>.*<dd>テスト事業者<\/dd>.*<dd>テスト団体<\/dd>/s);
        assert.match(main.innerHTML, /notify@example.test/);
        assert.match(main.innerHTML, /パスワードを変更/);
        assert.doesNotMatch(main.innerHTML, /<form|<input|変更を保存|legacy/);
    }
});

test("an ordinary user can enable their own authenticator from the profile and see its status", async (t) => {
    const oldNavigator = Object.getOwnPropertyDescriptor(globalThis, "navigator");
    Object.defineProperty(globalThis, "navigator", { configurable: true, value: { onLine: true } });
    t.after(() => {
        if (oldNavigator) Object.defineProperty(globalThis, "navigator", oldNavigator);
        else delete globalThis.navigator;
    });
    const user = { id: 7, admin: false, mfa: false };
    const setupButton = {};
    const main = {
        innerHTML: "",
        querySelector(selector) {
            if (selector === "#mfa") return this.innerHTML.includes('id="mfa"') ? setupButton : null;
            return {};
        },
    };
    const requests = [];
    const prompts = [];
    const answers = [{ password: "test-password" }, { code: "123456" }, { code: "654321" }];
    const context = {
        user, e: String, field: (label) => label,
        ask: async (_title, html) => {
            prompts.push(html);
            assert(answers.length);
            return answers.shift();
        },
        api: async (path, _method, body) => {
            requests.push(path);
            if (path === "session") return { user: { ...user, mfa: true } };
            assert.equal(body.password, "test-password");
            if (!body.code) return { secret: "synthetic-key" };
            if (body.code === "123456") throw Object.assign(new Error("コードを確認してください。"), { status: 422 });
            assert.equal(body.code, "654321");
            return { ok: true };
        },
        setUser(updated) { this.user = updated; },
        render() { return profilePage(this, main); },
    };
    await profilePage(context, main);
    assert.match(main.innerHTML, /二段階認証を設定/);
    await setupButton.onclick();
    assert.deepEqual(requests, ["accounts/7/mfa", "accounts/7/mfa", "accounts/7/mfa", "session"]);
    assert.match(prompts[1], /synthetic-key/);
    assert.match(prompts[2], /role="alert"/);
    assert.match(main.innerHTML, /二段階認証は有効です/);
    assert.doesNotMatch(main.innerHTML, /id="mfa"|synthetic-key/);
});

test("profile requires the code and current password together, and retries without resending the email", async () => {
    const elements = { "#email": {}, "#pass": {}, "#logout": {}, form: {} };
    const user = { id: 1, name: "検証用", login_id: "example" };
    const requests = [];
    const prompts = [];
    const answers = [
        { email: "new@example.test" },
        { code: "123456", current_password: "incorrect" },
        { code: "123456", current_password: "correct" },
    ];
    const context = {
        user, e: String,
        field: (label, key, value, type, options) =>
            `<label>${label}<input type="${type}" name="${key}" value="${value}" ${options}></label>`,
        ask: async (title, fields) => {
            prompts.push(fields);
            return answers.shift();
        },
        api: async (path, method, body) => {
            requests.push({ path, method, body });
            if (body?.current_password === "incorrect")
                throw Object.assign(new Error("パスワードを確認してください。"), { status: 422 });
            if (path === "session") return { user };
        },
        setUser() {}, notice() {}, render() {},
    };
    await profilePage(context, { querySelector: (selector) => elements[selector] });
    await elements["#email"].onclick();
    assert.deepEqual(requests.map((r) => r.path), ["accounts/1/email", "email/email", "email/email", "session"]);
    assert.deepEqual(requests[0].body, { email: "new@example.test" });
    assert.deepEqual(requests[2].body, { login_id: "example", code: "123456", current_password: "correct" });
    assert.match(prompts[1], /type="password" name="current_password".*autocomplete="current-password"/);
    assert.match(prompts[2], /role="alert"/);
    assert.doesNotMatch(prompts[2], /incorrect/);
});

test("legacy cached reports retain draft values and form labels without unrelated site or inspector data", () => {
    const original = {
        kind: "monthly", token: "draft-token", fields: { current_all: "0.00" },
        snapshot: {
            profile: { emergency: "private contact" },
            settings: {
                billing: { bank: "private bank" }, multiplier: 0,
                equipment: [
                    { id: "tr", name: "変圧器", type: "transformer", properties: [{ id: "p", name: "判定", type: "choice" }] },
                    { id: "m", name: "遮断器", type: "machine" },
                ],
                annual_tests: ["ground"],
                test_points: [{ id: "g", kind: "ground", name: "測定点" }, { id: "l", kind: "low" }],
            },
        },
    };
    const draft = offlineEntry("draft:one", original);
    assert.deepEqual(draft.snapshot, { settings: { multiplier: 0, equipment: [{ id: "tr", name: "変圧器", type: "transformer" }] } });
    assert.deepEqual(draft.fields, original.fields);
    assert.equal(draft.token, original.token);
    const bundle = offlineEntry("bundle:site", { customer: { id: "site" }, reports: [{ ...original, kind: "annual" }] });
    assert.deepEqual(bundle.reports[0].snapshot.settings.test_points, [{ id: "g", kind: "ground", name: "測定点" }]);
    assert.deepEqual(bundle.reports[0].snapshot.settings.equipment[0].properties, original.snapshot.settings.equipment[0].properties);
    assert.equal(bundle.reports[0].snapshot.profile, undefined);
    assert.equal(bundle.reports[0].snapshot.settings.billing, undefined);
    assert.deepEqual(offlineEntry("bundle:site", bundle), bundle);
    const unsaved = { fields: { current_all: "0" } };
    assert.equal(offlineEntry("draft:new", unsaved), unsaved);
});
test("PWA installs every shell asset and never caches private routes or sends changes on reconnect", async () => {
    const events = new Map();
    let shell;
    const cache = {
        addAll: async (keys) => {
            shell = keys;
        },
        match: async (key) => key,
    };
    const self = {
        location: { origin: "https://inspection.test" },
        addEventListener: (name, fn) => events.set(name, fn),
        skipWaiting: () => {},
    };
    const caches = { open: async () => cache };
    const code = await readFile(
        new URL("../../public/sw.js", import.meta.url),
        "utf8",
    );
    vm.runInNewContext(code, { self, caches, URL, Promise });
    let pending;
    events.get("install")({ waitUntil: (v) => (pending = v) });
    await pending;
    for (const path of shell)
        await access(new URL("../../public" + path, import.meta.url));
    assert(shell.includes("/editor.js"));
    assert(!events.has("sync"));
    for (const path of [
        "/api/customers",
        "/api/token",
        "/provision",
        "/api/reports/123/pdf/main",
    ]) {
        let cached = false;
        events.get("fetch")({
            request: {
                url: self.location.origin + path,
                method: "GET",
                mode: "navigate",
            },
            respondWith: () => (cached = true),
        });
        assert.equal(cached, false);
    }
    for (const path of ["/", "/first-login", "/first-login/"]) {
        let offline;
        events.get("fetch")({
            request: {
                url: self.location.origin + path,
                method: "GET",
                mode: "navigate",
            },
            respondWith: (p) => (offline = p),
        });
        assert.equal(await offline, "/workspace.html");
    }
    let submitted = false;
    events.get("fetch")({
        request: {
            url: self.location.origin + "/api/customers",
            method: "PUT",
        },
        respondWith: () => (submitted = true),
    });
    assert.equal(submitted, false);
});
test("invoice and receipt use their own decimal tax and rounding rules", () => {
    const lines = [{ quantity: "1.25", price: "100.1" }];
    assert.equal(amount(lines[0]), "125.125");
    assert.deepEqual(total("invoice", lines), {
        subtotal: "113.75",
        tax: "11.375",
        total: "125.125",
    });
    assert.deepEqual(total("receipt", lines), {
        subtotal: "125.125",
        tax: "13",
        total: "139",
    });
    assert.equal(
        total("invoice", Array(28).fill({ quantity: 2, price: 110 })).total,
        "6,160",
    );
});
