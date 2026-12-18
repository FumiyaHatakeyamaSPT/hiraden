import assert from "node:assert/strict";
import test from "node:test";
import { reportPage } from "../../public/editor.js";

async function openEditor(t, kind, { isNew = false, mode = isNew ? "new" : "edit", registered = {}, draft = null, role = "manager", peek = false } = {}) {
    const connection = { online: true };
    t.mock.getter(globalThis, "navigator", () => ({ onLine: connection.online }));
    t.mock.method(globalThis, "FormData", function (form) {
        return { get: (name) => form.elements[name]?.value ?? null };
    });
    const main = new EventTarget();
    const form = new EventTarget();
    const nodes = new Map([[".report-body", form]]);
    const finance = ["invoice", "receipt"].includes(kind);
    const writable = role !== "viewer" && !registered?.copied && (finance || mode === "new" || mode === "edit");
    const selectors = ["#groups", "#pin-date", "#states", "#complete", "#pdf",
        ...(finance ? ["#lines", "#line-add", "#total", ".finance-save-status", ...(writable ? ["#stash"] : [])] : writable ? ["#stash", "#toggle"] : []),
        ...(kind === "receipt" && writable ? ["#receipt-line-count"] : [])];
    for (const selector of selectors)
        nodes.set(selector, { textContent: "", classList: { toggle() {} } });
    main.isConnected = true;
    t.after(() => { main.isConnected = false; });
    main.querySelector = form.querySelector = (selector) => nodes.get(selector) ?? null;
    main.querySelectorAll = () => [];
    form.elements = { date: { value: "2026-06-01" }, common_subject: { type: "text", value: "" } };
    const rows = [];
    if (finance) {
        const appendRows = (html) => {
            for (const markup of html.split('<div class="line">').slice(1)) {
                const fields = Object.fromEntries([...markup.matchAll(/<input name="([^"]+)" value="([^"]*)">/g)]
                    .map(([, name, value]) => [`[name=${name}]`, { value }]));
                fields[".amount"] = {};
                rows.push({ querySelector: (selector) => fields[selector], remove() { rows.splice(rows.indexOf(this), 1); } });
            }
        };
        const container = nodes.get("#lines");
        Object.defineProperty(container, "innerHTML", { set(html) { rows.length = 0; appendRows(html); } });
        container.insertAdjacentHTML = (_position, html) => appendRows(html);
    }
    form.querySelectorAll = (selector) => selector === ".line" ? rows : [];

    const customer = { id: "test-customer", role, owned: true, settings: {} };
    const report = { id: "test-report", customer_id: customer.id, kind, version: 1, date: form.elements.date.value,
        complete: false, fields: finance ? { lines: [{ name: "テスト作業", quantity: "2", price: "100" }] } : {}, ...registered };
    const local = draft && { ...report, ...draft, dirty: true };
    form.elements.common_subject.value = (local || report).fields.common_subject ?? "";
    form.elements.date.value = (local || report).date;
    form.reportValidity = () => true;
    const catalog = Object.fromEntries(["finance", "visit", "current", "confirmed", "panel", "inspection", "notes"]
        .map((section) => [section, { fields: [] }]));
    catalog.common = { fields: [{ key: "subject", label: "件名", type: "text" }] };
    const writes = [], requests = [], messages = [], drops = [], peekUpdates = [];
    const bundle = { customer, reports: isNew || registered === null ? [] : [report] };
    const ctx = {
        catalog, scope: "test", user: {}, names: { [kind]: kind },
        e: String, field: (_label, key, value) => `<input name="${key}" value="${value ?? ""}">`, today: () => report.date, displayTime: String,
        get online() { return connection.online; },
        bundle: async () => {
            assert.equal(peek, false);
            return bundle;
        },
        device: {
            activeScope: () => "test", read: async (_scope, key) => key.startsWith("draft:") ? local : null,
            put: async (scope, key, data) => writes.push({ key, data }), drop: async (_scope, key) => drops.push(key),
        },
        api: async (path, method, data) => {
            requests.push({ path, method, data: structuredClone(data) });
            if (path === "customers/" + customer.id) return bundle;
            return { report };
        },
        notice: (message) => messages.push(message), message: (message) => messages.push(message),
        setPersist() {}, render: async () => {},
    };
    const routes = [];
    const previousHistory = Object.getOwnPropertyDescriptor(globalThis, "history");
    Object.defineProperty(globalThis, "history", { configurable: true, value: {
        replaceState: (_state, _title, route) => routes.push(route),
    } });
    t.after(() => {
        if (previousHistory) Object.defineProperty(globalThis, "history", previousHistory);
        else delete globalThis.history;
    });
    await reportPage(ctx, main, customer.id, report.id, kind, mode, {
        peek, onSaved: (updated) => peekUpdates.push(updated),
    });
    return {
        ctx, writes, requests, messages, main, form, routes, drops, peekUpdates,
        status: nodes.get(".finance-save-status"),
        setOnline(online) {
            connection.online = online;
            main.dispatchEvent(new Event("connectionchange"));
        },
        edit(value) {
            form.elements.common_subject.value = value;
            form.oninput({ target: form.elements.common_subject });
        },
        submit: () => form.onsubmit({ preventDefault() {} }),
    };
}

test("receipts display their 12-line limit and allow a replacement after removing a line", async (t) => {
    const editor = await openEditor(t, "receipt", { isNew: true });
    const count = editor.form.querySelector("#receipt-line-count");
    const add = editor.form.querySelector("#line-add");
    assert.match(editor.main.innerHTML, /id="receipt-line-count" role="status"/);
    assert.equal(count.textContent, "明細 1 / 12件");
    for (let i = 0; i < 11; i++) add.onclick();
    assert.match(count.textContent, /明細 12 \/ 12件.*上限に達しました/);
    assert.equal(add.disabled, true);
    add.onclick();
    assert.equal(editor.form.querySelectorAll(".line").length, 12);

    const row = editor.form.querySelectorAll(".line").at(-1);
    editor.form.querySelector("#lines").onclick({ target: { matches: () => true, closest: () => row } });
    assert.equal(count.textContent, "明細 11 / 12件");
    assert.equal(add.disabled, false);
    add.onclick();
    assert.equal(add.disabled, true);
});

test("invoices allow a thirteenth line without showing the receipt count", async (t) => {
    const lines = Array.from({ length: 12 }, () => ({ name: "テスト作業", quantity: "1", price: "100" }));
    const editor = await openEditor(t, "invoice", { registered: { fields: { lines } } });
    const add = editor.form.querySelector("#line-add");
    add.onclick();
    assert.equal(editor.form.querySelectorAll(".line").length, 13);
    assert.ok(!add.disabled);
    assert.doesNotMatch(editor.main.innerHTML, /receipt-line-count/);
});

function pdfControls(t, editor) {
    let dialog;
    const tabs = [], downloads = [];
    editor.main.ownerDocument = {
        createElement: () => ({
            setAttribute() {}, showModal() { this.open = true; },
            close() { this.open = false; this.onclose(); }, remove() {},
        }),
    };
    editor.main.append = (element) => { dialog = element; };
    const previousWindow = Object.getOwnPropertyDescriptor(globalThis, "window");
    Object.defineProperty(globalThis, "window", { configurable: true, value: { open() {
        const tab = { close() { this.closed = true; } };
        tabs.push(tab);
        return tab;
    } } });
    t.after(() => {
        if (previousWindow) Object.defineProperty(globalThis, "window", previousWindow);
        else delete globalThis.window;
    });
    editor.ctx.binary = async (path) => { downloads.push(path); return "blob:test"; };
    const click = (dataset) => ({
        target: { closest: (selector) => ["a,button[data-pdf-part]", "button[data-action]"].includes(selector) ? { dataset } : null },
        preventDefault() {},
    });
    return {
        tabs, downloads, get dialog() { return dialog; },
        open: (part = "main") => editor.form.querySelector("#pdf").onclick(click({ pdfPart: part })),
        choose: (action) => dialog.onclick(click({ action })),
    };
}

test("a reopened annual draft offers an optional comparison and can reprint either registered PDF without a write", async (t) => {
    const editor = await openEditor(t, "annual", {
        mode: "view",
        registered: { fields: { common_subject: "登録時の件名" } },
        draft: { fields: { common_subject: "新しい件名" }, complete: true },
    });
    assert.match(editor.main.innerHTML, /閲覧モード/);
    assert.match(editor.main.innerHTML, /href="#\/report\/test-customer\/test-report\/annual\/edit">下書きを編集/);
    assert.doesNotMatch(editor.main.innerHTML, /<form|登録・更新|アーカイブへ移動/);
    assert.match(editor.form.querySelector("#groups").innerHTML, /登録時の件名/);
    assert.doesNotMatch(editor.form.querySelector("#groups").innerHTML, /新しい件名|<input/);
    const pdf = pdfControls(t, editor);
    for (const part of ["machines", "tests"]) {
        await pdf.open(part);
        assert.equal(pdf.dialog.open, true);
        assert.match(pdf.dialog.innerHTML, /一時保存した内容/);
        assert.match(pdf.dialog.innerHTML, /<details[^>]*><summary>変更内容を確認（2件）/);
        assert.match(pdf.dialog.innerHTML, /登録時の件名<\/td><td>新しい件名/);
        assert.match(pdf.dialog.innerHTML, /未完了<\/td><td>完了/);
        assert.doesNotMatch(pdf.dialog.innerHTML, /<details[^>]* open|点検日/);
        assert.match(pdf.dialog.innerHTML, /下書きを編集/);
        assert.doesNotMatch(pdf.dialog.innerHTML, /変更を登録してPDFを開く/);
        await pdf.choose("registered");
    }
    assert.deepEqual(pdf.downloads, ["reports/test-report/pdf/machines?version=1", "reports/test-report/pdf/tests?version=1"]);
    assert.deepEqual(editor.requests, []);
    assert.deepEqual(editor.writes, []);
});

test("edit mode reopens the local draft and offers a way back to the registered report", async (t) => {
    const editor = await openEditor(t, "monthly", {
        draft: { fields: { common_subject: "編集中の下書き" } },
    });
    assert.match(editor.main.innerHTML, /編集中/);
    assert.match(editor.main.innerHTML, /href="#\/report\/test-customer\/test-report\/monthly">閲覧に戻る/);
    assert.match(editor.main.innerHTML, /登録・更新/);
    assert.match(editor.form.querySelector("#groups").innerHTML, /<input name="common_subject" value="編集中の下書き">/);
});

test("a viewer cannot enter edit mode even through its direct URL", async (t) => {
    const editor = await openEditor(t, "monthly", {
        role: "viewer", draft: { fields: { common_subject: "端末の下書き" } },
    });
    assert.match(editor.main.innerHTML, /閲覧専用/);
    assert.doesNotMatch(editor.main.innerHTML, /data-report-edit|登録・更新/);
    assert.doesNotMatch(editor.form.querySelector("#groups").innerHTML, /端末の下書き|<input/);
    assert.equal(editor.form.onsubmit, undefined);
});

test("the report management preview displays the registered report without using its local draft as content", async (t) => {
    const editor = await openEditor(t, "monthly", {
        peek: true, mode: "view",
        registered: { fields: { common_subject: "登録済みの点検" } },
        draft: { fields: { common_subject: "端末の下書き" } },
    });
    assert.match(editor.main.innerHTML, /閲覧モード/);
    assert.match(editor.main.innerHTML, /<button[^>]*data-report-edit>下書きを編集/);
    assert.doesNotMatch(editor.main.innerHTML, /登録・更新/);
    assert.match(editor.form.querySelector("#groups").innerHTML, /登録済みの点検/);
    assert.doesNotMatch(editor.form.querySelector("#groups").innerHTML, /端末の下書き/);
    assert.deepEqual(editor.requests.map(({ path }) => path), ["customers/test-customer"]);
    assert.deepEqual(editor.writes, []);
});

test("saving inside the report management panel updates the panel without opening the full-page editor", async (t) => {
    const editor = await openEditor(t, "monthly", { peek: true, mode: "edit" });
    assert.match(editor.main.innerHTML, /<button[^>]*data-report-view>閲覧に戻る/);
    assert.match(editor.main.innerHTML, /登録・更新/);
    const request = editor.ctx.api;
    editor.ctx.api = async (...args) => {
        const result = await request(...args);
        return { report: { ...result.report, ...args[2], version: 2 } };
    };
    editor.edit("パネルの更新");
    await editor.submit();
    assert.equal(editor.requests[1].method, "PUT");
    assert.equal(editor.peekUpdates[0].reports[0].fields.common_subject, "パネルの更新");
    assert.deepEqual(editor.routes, []);
    assert.deepEqual(editor.drops, ["draft:test-report"]);
});

test("a viewer cannot edit a report inside the report management panel", async (t) => {
    const editor = await openEditor(t, "monthly", { peek: true, mode: "edit", role: "viewer" });
    assert.match(editor.main.innerHTML, /閲覧専用/);
    assert.doesNotMatch(editor.main.innerHTML, /data-report-edit|登録・更新/);
});

test("the report management preview requires an online registered report even when a local draft exists", async (t) => {
    await assert.rejects(openEditor(t, "monthly", {
        peek: true, mode: "view", registered: null,
        draft: { version: 0, fields: { common_subject: "未登録の点検" } },
    }), /書類が見つかりません/);
});

test("a local-only report can be viewed and reopened for editing before its first registration", async (t) => {
    const editor = await openEditor(t, "monthly", {
        mode: "view", registered: null, draft: { version: 0, fields: { common_subject: "未登録の点検" } },
    });
    assert.match(editor.main.innerHTML, /未登録の下書き/);
    assert.match(editor.main.innerHTML, /下書きを編集/);
    assert.match(editor.form.querySelector("#groups").innerHTML, /未登録の点検/);
    assert.equal(editor.form.querySelector("#pdf").innerHTML, "");
});

test("a live edit can be reviewed or cancelled before saving and opening the confirmed version", async (t) => {
    const editor = await openEditor(t, "monthly", { registered: { fields: { common_subject: 0 } } });
    const pdf = pdfControls(t, editor);
    editor.edit("");
    await pdf.open();
    assert.match(pdf.dialog.innerHTML, /入力中の変更/);
    assert.match(pdf.dialog.innerHTML, /<td>0<\/td><td>（空欄）/);
    assert.deepEqual(pdf.tabs, []);
    await pdf.choose("back");
    assert.deepEqual(editor.requests, []);
    await editor.form.querySelector("#stash").onclick();
    await pdf.open();
    assert.match(pdf.dialog.innerHTML, /一時保存した内容/);
    const save = editor.ctx.api;
    editor.ctx.api = async (...args) => {
        const result = await save(...args);
        return { report: { ...result.report, version: 2 }, saved_version: 2 };
    };
    await pdf.choose("register");
    assert.equal(editor.requests.length, 1);
    assert.equal(editor.requests[0].data.fields.common_subject, "");
    assert.deepEqual(pdf.downloads, ["reports/test-report/pdf/main?version=2"]);
    assert.deepEqual(editor.routes, ["#/report/test-customer/test-report/monthly"]);
});

test("a saved draft with identical values or an edit reverted to the registered value opens directly", async (t) => {
    const editor = await openEditor(t, "monthly", { registered: { fields: { common_subject: null } }, draft: { fields: {} } });
    const pdf = pdfControls(t, editor);
    await pdf.open();
    editor.edit("記入後に取り消し");
    editor.edit("");
    await pdf.open();
    assert.equal(pdf.dialog, undefined);
    assert.equal(pdf.downloads.length, 2);
    assert.doesNotMatch(editor.main.querySelector("#states").innerHTML, /未登録の変更あり/);
    assert.deepEqual(editor.requests, []);
});

test("failed or invalid registration never opens an outdated PDF and keeps the draft", async (t) => {
    const editor = await openEditor(t, "monthly");
    const pdf = pdfControls(t, editor);
    editor.edit("変更後");
    await pdf.open();
    editor.form.reportValidity = () => false;
    await pdf.choose("register");
    assert.deepEqual(pdf.tabs, []);
    editor.form.reportValidity = () => true;
    await pdf.open();
    editor.ctx.api = async () => { throw Object.assign(new Error("競合"), { status: 409, current: {} }); };
    await assert.rejects(pdf.choose("register"), /別の更新/);
    assert.equal(pdf.tabs[0].closed, true);
    assert.deepEqual(pdf.downloads, []);
    assert.equal(editor.writes.at(-1).data.fields.common_subject, "変更後");
});

for (const kind of ["invoice", "receipt"]) {
    test(kind + " starts with one empty detail line and quantity one", async (t) => {
        const editor = await openEditor(t, kind, { isNew: true });
        const rows = editor.form.querySelectorAll(".line");
        assert.equal(rows.length, 1);
        assert.deepEqual(["lineName", "quantity", "price"].map((name) => rows[0].querySelector(`[name=${name}]`).value), ["", "1", ""]);
        assert.deepEqual(editor.writes, []);
    });

    test(kind + " saves offline changes without registering them automatically", async (t) => {
        const editor = await openEditor(t, kind);
        editor.edit("テスト用点検費");
        editor.setOnline(false);
        await editor.submit();
        assert.match(editor.status.textContent, /オフライン/);
        assert.match(editor.status.textContent, /未登録/);
        assert.match(editor.messages[0], /この端末に保存/);
        assert.equal(editor.writes[0].data.fields.common_subject, "テスト用点検費");
        editor.setOnline(true);
        assert.match(editor.status.textContent, /まだ登録されていません/);
        assert.deepEqual(editor.requests, []);
        await editor.submit();
        assert.equal(editor.requests.length, 1);
        assert.equal(editor.requests[0].data.fields.common_subject, "テスト用点検費");
        assert.deepEqual(editor.requests[0].data.fields.lines, [{ name: "テスト作業", quantity: "2", price: "100" }]);
        assert.equal(editor.messages.at(-1), "オンライン登録が完了しました。");
        assert.deepEqual(editor.drops, ["draft:test-report", "saved:test-report"]);
        assert.equal(editor.status.textContent, "");
    });
}

test("a new invoice retries the same request after a lost reply", async (t) => {
    const editor = await openEditor(t, "invoice", { isNew: true });
    const line = editor.form.querySelectorAll(".line")[0];
    line.querySelector("[name=lineName]").value = "テスト作業";
    line.querySelector("[name=price]").value = "100";
    const respond = editor.ctx.api;
    editor.ctx.api = async (...args) => {
        const result = await respond(...args);
        if (editor.requests.length === 1) throw new TypeError("Response lost");
        return result;
    };
    editor.edit("テスト用新規請求");
    await editor.submit();
    assert.match(editor.status.textContent, /登録結果を確認できません/);
    assert.deepEqual(editor.messages, []);
    editor.setOnline(false);
    await editor.submit();
    editor.setOnline(true);
    assert.equal(editor.requests.length, 1);
    assert.match(editor.status.textContent, /登録結果を確認できません/);
    await editor.submit();
    assert.equal(editor.requests.length, 2);
    assert.equal(editor.requests[0].data.version, 0);
    assert.ok(editor.requests[0].data.token);
    assert.deepEqual(editor.requests[1], editor.requests[0]);
    assert.equal(editor.messages.at(-1), "オンライン登録が完了しました。");
    assert.deepEqual(editor.drops, ["draft:test-report", "saved:test-report"]);
});

test("editing a receipt after an unconfirmed save sends the revised values with a fresh token", async (t) => {
    const editor = await openEditor(t, "receipt");
    const respond = editor.ctx.api;
    editor.ctx.api = async (...args) => {
        await respond(...args);
        throw Object.assign(new Error("Unavailable"), { status: 503 });
    };
    editor.edit("変更前");
    await editor.submit();
    editor.edit("変更後");
    editor.ctx.api = respond;
    await editor.submit();
    assert.notEqual(editor.requests[0].data.token, editor.requests[1].data.token);
    assert.equal(editor.requests[1].data.fields.common_subject, "変更後");
});

for (const kind of ["monthly", "annual"]) {
    test(kind + " still saves its draft on the device when submitted offline", async (t) => {
        const editor = await openEditor(t, kind);
        editor.edit("点検テスト");
        editor.setOnline(false);
        await editor.submit();
        assert.equal(editor.requests.length, 0);
        assert.deepEqual(editor.writes.map(({ key }) => key), ["draft:test-report", "saved:test-report"]);
        assert.equal(editor.writes[0].data.fields.common_subject, "点検テスト");
        assert.match(editor.messages[0], /この端末に保存しました/);
    });
}

test("a saved financial draft reopens without sending it and can be explicitly saved", async (t) => {
    const editor = await openEditor(t, "receipt", { draft: {
        fields: { common_subject: "保存した未登録の入力" }, savedAt: "2026-12-10T08:00:00Z",
    } });
    assert.equal(editor.form.elements.common_subject.value, "保存した未登録の入力");
    assert.match(editor.status.textContent, /まだ登録されていません/);
    editor.edit("続きの入力");
    await editor.form.querySelector("#stash").onclick();
    assert.equal(editor.writes[0].data.fields.common_subject, "続きの入力");
    assert.equal(editor.requests.length, 0);
});
