import { setDialogContent } from "./dialog.js";
import * as device from "./device.js";
import { customerForm, customerPage, reportPage } from "./editor.js";
import { officePage, sharingPage, profilePage, resetOffice } from "./office.js";
const app = document.querySelector("#app"),
    dialog = document.querySelector("#dialog");
const e = (value) =>
    String(value ?? "").replace(
        /[&<>"']/g,
        (s) =>
            ({
                "&": "&amp;",
                "<": "&lt;",
                ">": "&gt;",
                '"': "&quot;",
                "'": "&#39;",
            })[s],
    );
const today = () =>
    new Intl.DateTimeFormat("sv-SE", { timeZone: "Asia/Tokyo" }).format(
        new Date(),
    );
const displayTime = (value) =>
    value ? new Date(value).toLocaleString("ja-JP") : "未保存";
const names = {
    monthly: "点検報告書",
    annual: "精密報告書",
    invoice: "請求書",
    receipt: "領収書",
};
function showCustomerFormNotice() {
    const inline = document.querySelector("#customer-form-notice");
    if (!inline) return;
    const region = document.querySelector("#notice");
    inline.textContent = region.classList.contains("customer-draft-notice") ? region.textContent : "";
}
const notice = (msg, { customerDraft = false } = {}) => {
    const n = document.querySelector("#notice");
    n.classList.toggle("customer-draft-notice", customerDraft);
    n.textContent = msg;
    showCustomerFormNotice();
    clearTimeout(notice.timer);
    notice.timer = setTimeout(() => {
        n.textContent = "";
        showCustomerFormNotice();
    }, 5500);
};
function ask(title, html, ok = "決定", cancel = "戻る") {
    if (dialog.open) dialog.close("cancel");
    setDialogContent(dialog, title, `${html}<div class="actions"><button type="button" data-cancel>${e(cancel)}</button><button class="primary">${e(ok)}</button></div>`, { form: true });
    const form = dialog.querySelector("form");
    dialog.returnValue = "";
    return new Promise((resolve) => {
        dialog.onclose = () => {
            const answer = dialog.returnValue === "ok" ? Object.fromEntries(new FormData(form)) : null;
            form.reset();
            form.remove();
            dialog.onclose = null;
            resolve(answer);
        };
        form.onsubmit = (ev) => {
            ev.preventDefault();
            dialog.close("ok");
        };
        form.querySelector("[data-cancel]").onclick = () =>
            dialog.close("cancel");
        dialog.showModal();
    });
}
function message(msg) {
    if (dialog.open) {
        notice(msg);
        return;
    }
    setDialogContent(dialog, msg, "<button autofocus>閉じる</button>", { message: true });
    dialog.onclose = null;
    dialog.querySelector("button").onclick = () => dialog.close();
    dialog.showModal();
}
function field(label, key, value = "", type = "text", extra = "") {
    return `<label>${e(label)}<input type="${e(type)}" name="${e(key)}" value="${e(value)}" ${extra}></label>`;
}
let scope = null,
    user = null,
    csrf = "",
    expires = 0,
    lastActivity = Date.now(),
    persist = null,
    revision = 0,
    locked = false,
    cachedCatalog,
    search = "",
    page = 1,
    lastCustomer = "",
    sort = "name";
let reconnecting = false,
    reachable = navigator.onLine,
    afterReconnect = false;
function network(state) {
    const changed = reachable !== state;
    reachable = state;
    const el = document.querySelector("#net");
    if (el) {
        el.textContent = state ? "オンライン" : "オフライン";
        el.classList.toggle("off", !state);
    }
    if (changed)
        document.querySelector("#content")?.dispatchEvent(new Event("connectionchange"));
}
const storageKey = (s) => `inspection.last.${s}`;
function touch() {
    if (user && !locked) {
        lastActivity = Date.now();
        sessionStorage.setItem(storageKey(scope), String(lastActivity));
    }
}
for (const ev of ["pointerdown", "keydown", "input"])
    document.addEventListener(ev, touch, { passive: true });
async function api(path, method = "GET", data) {
    if (method !== "GET" && !csrf) csrf = (await token()).csrf;
    const requested = scope;
    afterReconnect = false;
    if (requested && device.activeScope() !== requested)
        throw new Error("別のタブでアカウントが変更されました。");
    const res = await fetch("/api/" + path, {
        method,
        credentials: "same-origin",
        cache: "no-store",
        headers: {
            Accept: "application/json",
            "Content-Type": "application/json",
            "X-CSRF-TOKEN": csrf,
            "X-Inspection-Account": scope || "",
        },
        body: data === undefined ? undefined : JSON.stringify(data),
    }).catch((err) => {
        network(false);
        throw err;
    });
    network(true);
    const value = await res.json().catch(() => ({}));
    if (requested !== scope || (requested && device.activeScope() !== requested))
        throw new Error("アカウントが変わりました。");
    if (!res.ok) {
        if (value.disabled && scope) {
            await device.clearScope(scope);
            if (accountIsCurrent(requested)) {
                device.activate(null);
                clearUser();
                loginScreen();
            }
        }
        if ((res.status === 401 || res.status === 419) && user && !locked) {
            await lock();
        }
        const retryAfter = res.status === 429 ? Number(res.headers.get("Retry-After")) : 0;
        const retryMessage = retryAfter > 0
            ? `操作回数の上限に達しました。${retryAfter}秒後にもう一度お試しください。`
            : "操作回数の上限に達しました。時間をおいて再度お試しください。";
        throw Object.assign(
            new Error(
                res.status === 429
                    ? retryMessage
                    : Object.values(value.errors || {})[0]?.[0] ||
                      value.message ||
                      "処理できませんでした。対象と権限を確認してください。",
            ),
            { status: res.status, current: value.current, apiError: typeof value.message === "string", mfaRequired: value.mfa_required === true },
        );
    }
    if (requested !== scope) throw new Error("アカウントが変わりました。");
    return value;
}
async function binary(path) {
    const res = await fetch("/api/" + path, {
        cache: "no-store",
        headers: { Accept: "application/json", "X-Inspection-Account": scope },
    });
    if (!res.ok) {
        if ([401, 419].includes(res.status)) await lock();
        const info = await res.json().catch(() => ({}));
        throw new Error(
            info.message ||
                "ファイルを取得できません。権限を確認してください。",
        );
    }
    const object = URL.createObjectURL(await res.blob());
    setTimeout(() => URL.revokeObjectURL(object), 180000);
    return object;
}
async function token() {
    const r = await fetch("/api/token", {
        cache: "no-store",
        headers: { Accept: "application/json" },
    });
    if (!r.ok) throw new Error("通信できません。");
    return r.json();
}
function resetList() {
    search = "";
    page = 1;
    lastCustomer = "";
    sort = "name";
    resetOffice();
}
function clearUser() {
    resetList();
    scope = null;
    user = null;
    csrf = "";
    persist = null;
    locked = false;
    revision++;
}
async function lock() {
    if (locked) return;
    await persist?.();
    persist = null;
    locked = true;
    csrf = "";
    loginScreen(true);
}
async function authenticate(credentials) {
    let data = credentials;
    while (true) {
        try {
            return await api("login", "POST", data);
        } catch (err) {
            if (!err.mfaRequired) throw err;
            const feedback = data.code ? `<p role="alert">${e(err.message)}</p>` : "";
            const answer = await ask("二段階認証", feedback + field(
                "認証アプリの6桁のコード", "code", "", "text",
                'required autofocus inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}"',
            ), "認証する");
            if (!answer) return null;
            data = { ...credentials, code: answer.code };
        }
    }
}
function loginScreen(again = false, loginId = "") {
    document.title = `${again ? "再ログイン" : "ログイン"} | 保安点検`;
    app.innerHTML = `<main class="narrow" id="content">
        <header class="login-heading">
            <div class="brand"><img src="/icons/icon-192.png" alt="">保安点検</div>
            <h1>${again ? "再ログイン" : "ログイン"}</h1>
            ${again ? "<p>同じログインIDで、保存した作業を再開できます。</p>" : ""}
        </header>
        <form id="login">
            <div class="login-field">
                <label for="login-id">ログインID</label>
                <input id="login-id" name="login_id" value="${e(again ? user?.login_id : loginId)}" required maxlength="80" aria-describedby="login_id-hint">
                <small id="login_id-hint"></small>
            </div>
            <div class="login-field">
                <label for="login-password">パスワード</label>
                <div class="password-control">
                    <input id="login-password" name="password" type="password" required maxlength="255" aria-describedby="password-hint">
                    <button id="show" type="button" aria-label="パスワードを表示" aria-controls="login-password" aria-pressed="false">${icon("eye")}</button>
                </div>
                <small id="password-hint"></small>
            </div>
            <button type="submit" class="primary">ログイン</button>
        </form>
        <div class="login-help">
            ${again ? "" : `<a href="/first-login${e(location.hash)}">初めてログインする方</a>`}
            <button type="button" id="reset">パスワードを再設定</button>
        </div>
    </main>`;
    const f = document.querySelector("#login");
    for (const name of ["login_id", "password"]) {
        const input = f.elements[name];
        const hint = document.getElementById(name + "-hint");
        let edited = Boolean(input.value);
        const showHint = () => {
            const missing = !input.value && edited;
            hint.textContent = missing ? input.labels[0].textContent + "を入力してください。" : "";
            input.setAttribute("aria-invalid", String(missing));
        };
        input.oninput = () => {
            edited = true;
            showHint();
        };
        input.oninvalid = () => {
            edited = true;
            showHint();
        };
        input.onblur = showHint;
    }
    const show = f.querySelector("#show");
    show.onclick = () => {
        const reveal = f.elements.password.type === "password";
        f.elements.password.type = reveal ? "text" : "password";
        show.setAttribute("aria-pressed", String(reveal));
        show.innerHTML = icon(reveal ? "eyeOff" : "eye");
    };
    const submit = f.querySelector('[type="submit"]');
    const controls = app.querySelectorAll("input, button");
    f.onsubmit = async (ev) => {
        ev.preventDefault();
        if (submit.disabled) return;
        const credentials = Object.fromEntries(new FormData(f));
        for (const control of controls) control.disabled = true;
        try {
            await flushLogout();
            csrf = (await token()).csrf;
            const previous = scope;
            const result = await authenticate(credentials);
            if (!result) return;
            await identify(result);
            if (previous && previous !== scope) history.replaceState(null, "", "#/home");
            await render();
        } catch (err) {
            message(
                err.status
                    ? err.message
                    : "通信できません。接続を確認して再度ログインしてください。",
            );
        } finally {
            for (const control of controls) control.disabled = false;
            if (f.isConnected && !dialog.open) submit.focus();
        }
    };
    document.querySelector("#reset").onclick = () => passwordDialog(f);
}
function passwordFormFields(loginId = "") {
    return `${field("ログインID", "login_id", loginId, "text", 'required maxlength="80"')}<p role="status">登録したメールアドレスに確認コードを送ります。</p><div data-fields></div>`;
}
function firstLoginScreen() {
    document.title = "初めてのパスワード設定 | 保安点検";
    app.innerHTML = `<main class="narrow" id="content">
        <header class="login-heading">
            <div class="brand"><img src="/icons/icon-192.png" alt="">保安点検</div>
            <h1>初めてのパスワード設定</h1>
            <p>案内メールに記載されたログインIDを入力してください。</p>
        </header>
        <form>${passwordFormFields()}<button type="submit" class="primary">確認コードを送る</button></form>
        <div class="login-help"><a href="/${e(location.hash)}">ログイン画面に戻る</a></div>
    </main>`;
    bindPasswordForm(app.querySelector("form"), true, (loginId) => {
        history.replaceState(null, "", "/" + location.hash);
        loginScreen(false, loginId);
        document.querySelector("#login-password").focus();
    });
}
function passwordDialog(login) {
    setDialogContent(dialog, "パスワード再設定", `${passwordFormFields(login.elements.login_id.value)}<div class="actions"><button type="button" data-cancel>戻る</button><button type="submit" class="primary">確認コードを送る</button></div>`, { form: true });
    const form = dialog.querySelector("form");
    form.querySelector("[data-cancel]").onclick = () => dialog.close();
    dialog.onclose = () => {
        form.reset();
        form.remove();
        dialog.onclose = null;
    };
    bindPasswordForm(form, false, (loginId) => {
        login.elements.login_id.value = loginId;
        login.elements.password.value = "";
        dialog.close();
        login.elements.password.focus();
    });
    dialog.showModal();
    form.elements.login_id.focus();
}
function bindPasswordForm(form, initial, onComplete) {
    const id = form.elements.login_id;
    const status = form.querySelector('[role="status"]');
    const submit = form.querySelector('[type="submit"]');
    const isOpen = () => form.isConnected && (initial || dialog.open);
    let resend;
    async function sendCode() {
        let hint;
        try {
            const result = await api(initial ? "setup" : "reset", "POST", { login_id: id.value });
            hint = `メールで届いた6桁のコードを5分以内に入力してください。再送は${result.resend_interval_seconds}秒間隔です。`;
        } catch (err) {
            if (err.status !== 429) throw err;
            hint = `${err.message} すでに届いた有効なコードは入力できます。`;
        }
        if (!isOpen()) return;
        status.textContent = hint;
        if (!resend) {
            form.querySelector("[data-fields]").innerHTML =
                field("確認コード", "code", "", "text", 'required inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code"') +
                field("新しいパスワード（8文字以上）", "password", "", "password", 'required minlength="8" maxlength="128" autocomplete="new-password"');
            resend = document.createElement("button");
            resend.type = "button";
            resend.textContent = "コードを再送";
            resend.onclick = () => run(sendCode);
            submit.before(resend);
            submit.textContent = initial ? "パスワードを設定" : "再設定する";
        }
        form.elements.code.focus();
    }
    async function run(action) {
        if (submit.disabled) return;
        submit.disabled = true;
        id.readOnly = true;
        if (resend) resend.disabled = true;
        try {
            await action();
        } catch (err) {
            if (err.status === 419) csrf = "";
            if (isOpen()) status.textContent = err.status ? err.message : "通信できません。接続を確認してもう一度お試しください。";
        } finally {
            submit.disabled = false;
            id.readOnly = Boolean(resend);
            if (resend) resend.disabled = false;
        }
    }
    form.onsubmit = (event) => {
        event.preventDefault();
        if (!resend) return run(sendCode);
        return run(async () => {
            await api(initial ? "verify/setup" : "verify/password", "POST", Object.fromEntries(new FormData(form)));
            if (!isOpen()) return;
            onComplete(id.value);
            notice("設定しました。新しいパスワードでログインしてください。");
        });
    };
}
async function identify(result) {
    const nextScope = `${result.user.company_id}/${result.user.id}`;
    if (scope !== nextScope) resetList();
    scope = nextScope;
    user = result.user;
    csrf = result.csrf;
    expires = result.expires;
    locked = false;
    device.activate(scope);
    localStorage.removeItem("inspection.signedout");
    await device.put(scope, "identity", { user, expires });
    touch();
    // Direct links and re-authentication may never visit the customer list.
    await checkPermissions();
}
async function flushLogout() {
    const previous = localStorage.getItem("inspection.logout.pending");
    if (!previous) return;
    const t = await token();
    const res = await fetch("/api/logout", {
        method: "POST",
        credentials: "same-origin",
        headers: {
            Accept: "application/json",
            "X-CSRF-TOKEN": t.csrf,
            "X-Inspection-Account": previous,
        },
    });
    if (res.ok || [401, 403, 409].includes(res.status))
        localStorage.removeItem("inspection.logout.pending");
    else
        throw Object.assign(
            new Error("ログアウトを完了できません。通信を確認してください。"),
            { status: res.status },
        );
}
async function logout() {
    await persist?.();
    const unsent = (await device.entries(scope)).some(
        (x) => x.key.startsWith("draft:") || x.value.localOnly || x.value.dirty,
    );
    if (
        !(await ask(
            "ログアウト",
            `<p>${unsent ? "未登録の下書きがあります。ログアウトするとこの端末の下書きも削除されます。" : "この端末に保存した顧客・報告書を削除します。"}</p>`,
            "ログアウトする",
        ))
    )
        return;
    localStorage.setItem("inspection.logout.pending", scope);
    if (navigator.onLine) {
        try {
            await flushLogout();
        } catch (err) {
            if (err.status) throw err;
        }
    }
    const old = scope;
    await device.clearScope(old);
    localStorage.setItem("inspection.signedout", "1");
    device.activate(null);
    clearUser();
    location.hash = "";
    loginScreen();
}
function accountIsCurrent(current) {
    return current && scope === current && device.activeScope() === current;
}

function showRevocation(current, removed) {
    if (!accountIsCurrent(current) || !user || locked || !removed.length) return;
    const [screen, id] = location.hash.replace(/^#\/?/, "").split("/");
    if (removed.includes(lastCustomer)) lastCustomer = "";
    if (["customer", "edit", "share", "report"].includes(screen) && removed.includes(id)) {
        persist = null;
        if (dialog.open) dialog.close("cancel");
        dialog.replaceChildren();
        app.querySelector("#content")?.replaceChildren();
        history.replaceState(null, "", "#/customers");
        render(true);
        notice("閲覧権限が終了した顧客を、この端末から削除しました。");
    } else if (screen === "customers" && app.querySelector(".shell")) {
        render(true);
    } else if (screen === "office" && app.querySelector('[data-tab="reports"][aria-pressed="true"]')) {
        const peek = app.querySelector(".report-peek[open]");
        if (removed.includes(peek?.dataset?.customerId)) {
            persist = null;
            if (dialog.open) dialog.close("cancel");
            dialog.replaceChildren();
            peek.close();
        }
        render();
    }
}

async function reconcileAccess(current, change) {
    const result = await device.reconcileAccess(current, change);
    if (result.removed.length) {
        // Other tabs receive the storage event. Keep no list of revoked customers on disk.
        showRevocation(current, result.removed);
        localStorage.setItem("inspection.access.changed", current);
        localStorage.removeItem("inspection.access.changed");
    }
    return result;
}

async function verifySaved(current, revision) {
    const rows = await device.entries(current);
    const customers = rows.filter((r) => r.key.startsWith("bundle:")).map((r) => r.value.customer);
    const peekCustomerId = app.querySelector(".report-peek[open]")?.dataset?.customerId;
    if (peekCustomerId && !customers.some(({ id }) => id === peekCustomerId)) {
        customers.push({ id: peekCustomerId });
    }
    const permissions = new Map();
    for (let start = 0; start < customers.length; start += 50) {
        const batch = customers.slice(start, start + 50);
        const query = new URLSearchParams();
        for (const customer of batch) {
            query.append("ids[]", customer.id);
            query.append("versions[" + customer.id + "]", customer.version ?? 0);
        }
        const res = await fetch("/api/access?" + query, {
            cache: "no-store",
            headers: { Accept: "application/json", "X-Inspection-Account": current },
        });
        if (!res.ok || !accountIsCurrent(current)) break;
        const { sites } = await res.json();
        if (!sites || typeof sites !== "object" || (Array.isArray(sites) && sites.length) || !accountIsCurrent(current)) break;
        const grants = new Map();
        for (const { id } of batch) {
            const grant = sites[id];
            if (!Object.hasOwn(sites, id)) grants.set(id, null);
            else if (grant?.role && Array.isArray(grant.ids)) grants.set(id, grant);
        }
        const result = await reconcileAccess(current, { sites: grants, revision });
        if (!result.applied) break;
        revision = result.revision;
        for (const [id, grant] of grants) permissions.set(id, grant);
    }
    return permissions;
}
async function refresh(passive = false, checkReports = true) {
    const current = scope;
    if (!accountIsCurrent(current)) return;
    const revision = (await device.read(current, "accessRevision")) ?? 0;
    let data;
    if (passive) {
        const res = await fetch("/api/customers", {
            cache: "no-store", headers: { Accept: "application/json", "X-Inspection-Account": current },
        });
        if (!accountIsCurrent(current)) return;
        network(true);
        if (!res.ok) {
            if (res.status === 403 && (await res.json()).disabled && accountIsCurrent(current)) {
                await device.clearScope(current);
                if (accountIsCurrent(current)) {
                    device.activate(null);
                    clearUser();
                    loginScreen();
                }
            }
            return;
        }
        data = await res.json();
    } else {
        data = await api("customers");
    }
    if (!accountIsCurrent(current) || !Array.isArray(data?.customers) ||
        data.customers.some((c) => !c?.id || !["manager", "editor", "viewer"].includes(c.role))) return;
    const result = await reconcileAccess(current, { customers: data.customers, revision });
    if (!result.applied) return;
    return checkReports ? verifySaved(current, result.revision) : new Map();
}
async function bundle(id, remote = true) {
    const current = scope;
    const local = await device.read(current, "customer:" + id);
    if (!accountIsCurrent(current)) throw new Error("アカウントが変わりました。");
    if (local?.localOnly) return { customer: local, reports: [] };
    if (navigator.onLine && remote) {
        for (let attempt = 0; attempt < 2; attempt++) {
            const revision = (await device.read(current, "accessRevision")) ?? 0;
            try {
                const data = await api("customers/" + id);
                const customer = structuredClone(data.customer);
                delete customer.settings.billing;
                const reports = data.reports.filter((r) => ["monthly", "annual"].includes(r.kind));
                const sites = new Map([[id, { role: customer.role, ids: reports.map((r) => r.id),
                    financial_ids: customer.owned ? data.reports.filter((r) => ["invoice", "receipt"].includes(r.kind)).map((r) => r.id) : [] }]]);
                const result = await reconcileAccess(current, { sites, detail: { customer, reports }, revision });
                if (!accountIsCurrent(current)) throw new Error("アカウントが変わりました。");
                if (result.applied) return data;
                if (attempt === 0) {
                    await refresh(true, false);
                    continue;
                }
                throw Object.assign(new Error("この顧客の閲覧権限を確認できません。"), { status: 409 });
            } catch (err) {
                if (err.status && err.status < 500) {
                    if (err.apiError && [403, 404, 410].includes(err.status) && accountIsCurrent(current)) {
                        await reconcileAccess(current, { sites: new Map([[id, null]]) });
                    }
                    throw err;
                }
                break;
            }
        }
    }
    const result = await device.read(current, "bundle:" + id);
    if (!accountIsCurrent(current)) throw new Error("アカウントが変わりました。");
    if (!result)
        throw new Error(
            "この顧客は端末に保存されていません。オンラインで顧客を開いてください。",
        );
    return result;
}
const paths = {
    home: "M3 10l9-7 9 7M5 9v12h5v-7h4v7h5V9",
    chevron: "m9 5 7 7-7 7",
    customers:
        "M3 7V5a1 1 0 0 1 1-1h5l2 3h9a1 1 0 0 1 1 1v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7Z",
    office: "M3 20h18M6 20V7l6-4 6 4v13m-9-9h1m4 0h1m-6 4h1m4 0h1",
    profile: "M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-8 9c0-8 16-8 16 0",
    search: "M16.5 10a6.5 6.5 0 1 1-13 0 6.5 6.5 0 0 1 13 0Z M15 15l5 5",
    plus: "M12 5v14M5 12h14",
    menu: "M3 5h18M3 12h18M3 19h18",
    close: "M5 5l14 14M19 5 5 19",
    eye: "M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12ZM15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z",
    eyeOff: "m3 3 18 18M9.5 5.3A12 12 0 0 1 12 5c6.5 0 10 7 10 7a18 18 0 0 1-3.2 4.1M6 6.5A19 19 0 0 0 2 12s3.5 7 10 7c1.7 0 3.2-.5 4.5-1.2M9.9 9.9a3 3 0 0 0 4.2 4.2",
    exit: "M10 4H4v16h6m-1-8h12m-5-5 5 5-5 5",
};
function icon(name) {
    return `<svg class="ui-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="${paths[name]}"/></svg>`;
}
function setMenuOpen(button, open) {
    button.setAttribute("aria-expanded", String(open));
    button.innerHTML = icon(open ? "close" : "menu");
}
window.matchMedia("(max-width: 768px)").addEventListener("change", () => {
    const button = app.querySelector(".menu-toggle");
    if (button) setMenuOpen(button, false);
});
function destinations() {
    return {
        customers: "顧客一覧",
        ...(user.admin ? { office: "管理者メニュー" } : {}),
        profile: "プロフィール",
    };
}
function homePage(main) {
    const descriptions = {
        customers: "顧客情報・設備・点検報告書・請求書・領収書",
        office: "報告管理・社員管理・顧客引継ぎ・アーカイブ",
        profile: "点検者情報・通知先・ログイン設定",
    };
    const links = Object.entries(destinations()).map(([key, label]) =>
        `<a href="#/${key}"><span class="home-icon">${icon(key)}</span><span><strong>${label}</strong><small>${descriptions[key]}</small></span>${icon("chevron")}</a>`,
    ).join("");
    main.innerHTML = `<div class="heading"><h1 id="home-title">メニュー</h1></div><nav class="home-links" aria-labelledby="home-title">${links}</nav>`;
}
function chrome(section) {
    const nav = Object.entries({ home: "メニュー", ...destinations() })
        .map(
            ([key, label]) =>
                `<a href="#/${key}" ${section === key ? 'aria-current="page"' : ""}>${icon(key)}${label}</a>`,
        )
        .join("");
    app.innerHTML = `<div class="shell"><aside class="rail">
        <div class="brand"><img alt="" src="/icons/icon-192.png">保安点検</div>
        <button class="menu-toggle" type="button" aria-label="業務メニュー" aria-expanded="false" aria-controls="workspace-nav">${icon("menu")}</button>
        <nav id="workspace-nav" aria-label="業務メニュー">${nav}</nav>
        <div class="identity"><div class="person"><span class="person-icon">${icon("profile")}</span><div><strong>${e(user.name)}</strong><small>${user.admin ? "会社管理者" : "利用者"}</small></div></div><button data-exit>${icon("exit")}ログアウト</button></div></aside><div class="workspace"><header class="top"><span class="company">${icon("office")}${e(user.company)}</span><span class="network ${reachable ? "" : "off"}" id="net">${reachable ? "オンライン" : "オフライン"}</span></header><main class="page" id="content"></main></div></div>`;
    const toggle = app.querySelector(".menu-toggle");
    const rail = app.querySelector(".rail");
    const menu = app.querySelector("#workspace-nav");
    const isOpen = () => toggle.getAttribute("aria-expanded") === "true";
    toggle.onclick = () => setMenuOpen(toggle, !isOpen());
    rail.onkeydown = (event) => {
        if (event.key === "Escape" && isOpen()) {
            setMenuOpen(toggle, false);
            toggle.focus();
        }
    };
    rail.onfocusout = (event) => {
        if (isOpen() && !rail.contains(event.relatedTarget)) {
            setMenuOpen(toggle, false);
        }
    };
    menu.onclick = (event) => {
        if (event.target.closest("a") && isOpen()) {
            setMenuOpen(toggle, false);
            toggle.focus();
        }
    };
    app.querySelector(".shell").addEventListener("click", (event) => {
        const path = event.composedPath();
        if (isOpen() && !path.includes(menu) && !path.includes(toggle)) {
            setMenuOpen(toggle, false);
        }
    });
    app.querySelector("[data-exit]").onclick = logout;
}
function go(path) {
    if (location.hash === "#/" + path) render();
    else location.hash = "/" + path;
}
const ctx = {
    api,
    binary,
    bundle,
    device,
    e,
    field,
    ask,
    message,
    notice,
    today,
    displayTime,
    names,
    go,
    refresh,
    logout,
    render,
    get scope() {
        return scope;
    },
    get online() {
        return reachable && navigator.onLine;
    },
    get user() {
        return user;
    },
    get catalog() {
        return cachedCatalog;
    },
    setPersist(fn) {
        persist = fn;
    },
    setUser(u) {
        user = u;
        return device.put(scope, "identity", { user, expires });
    },
};
async function list(main, cached) {
    if (!cached && navigator.onLine) {
        try {
            await refresh();
        } catch (err) {
            if (err.status && err.status < 500) throw err;
        }
    }
    const inventory = (await device.read(scope, "inventory")) || [];
    const local = (await device.entries(scope))
        .filter((x) => x.key.startsWith("customer:") && x.value.localOnly)
        .map((x) => x.value);
    const all = [
        ...local,
        ...inventory.filter((c) => !local.some((x) => x.id === c.id)),
    ];
    const owned = all.filter((c) => c.owned),
        count = (status) =>
            owned.reduce(
                (v, c) =>
                    v +
                    Object.values(c.status || {}).filter((s) => s === status)
                        .length,
                0,
            );
    const completed = count("完了"),
        pending = count("未完了");
    const metrics = user.admin
        ? `<section class="overview" aria-labelledby="monthly-title">
              <h2 id="monthly-title">今月の点検</h2>
              <dl class="metrics">${[
                  ["点検対象", completed + pending],
                  ["完了", completed],
                  ["未完了", pending],
              ]
                  .map(
                      ([label, value]) =>
                          `<div class="metric"><dt>${label}</dt><dd>${value}<span>件</span></dd></div>`,
                  )
                  .join("")}</dl>
           </section>`
        : "";
    main.innerHTML = `
        <div class="heading"><h1>顧客一覧</h1><button class="primary add-customer" id="new">${icon("plus")}顧客を追加</button></div>
        ${metrics}
        <section class="panel customer-list" aria-labelledby="list-title">
            <div class="list-heading"><h2 id="list-title">顧客リスト</h2><span class="count" id="result-count"></span></div>
            <div class="list-tools"><label>顧客名で検索<span class="search-field">${icon("search")}<input type="search" name="search" value="${e(search)}" placeholder="顧客名を入力"></span></label><label>並び順<select id="sort"><option value="name">顧客名順</option><option value="recent">更新が新しい順</option></select></label></div>
            <div id="results"></div>
        </section>`;
    main.querySelector("#new").onclick = () => go("new/" + crypto.randomUUID());
    const input = main.querySelector("[name=search]");
    const order = main.querySelector("#sort");
    order.value = sort;
    const inspectionColumns = [
        ["monthly", "月次"],
        ["annual", "年次"],
    ];
    const statusTags = new Map([
        ["完了", "tag done"],
        ["未完了", "tag pending"],
    ]);
    const draw = () => {
        const query = search.trim();
        const rows = all
            .filter((c) => c.name.includes(query))
            .sort((a, b) =>
                sort === "name"
                    ? a.name.localeCompare(b.name, "ja")
                    : String(b.updated_at).localeCompare(String(a.updated_at)),
            );
        page = Math.min(page, Math.max(1, Math.ceil(rows.length / 25)));
        const chunk = rows.slice((page - 1) * 25, page * 25);
        main.querySelector("#result-count").textContent = query
            ? `${all.length} 件中 ${rows.length} 件`
            : `${all.length} 件`;
        main.querySelector("#results").innerHTML = chunk.length
            ? `<div class="table-scroll"><table>
                <thead><tr>${inspectionColumns.map(([, label]) => `<th scope="col" class="inspection-status-col">${label}</th>`).join("")}<th scope="col">顧客名・所在地</th></tr></thead>
                <tbody>${chunk.map((c) => {
                    const statuses = inspectionColumns.map(([key]) => {
                        const status = c.status?.[key] || "対象外";
                        return `<td><span class="${statusTags.get(status) ?? "tag"}">${e(status)}</span></td>`;
                    }).join("");
                    return `<tr>${statuses}<td><a class="item-link" id="c-${e(c.id)}" href="#/customer/${e(c.id)}"><span class="customer-icon">${icon("office")}</span><span><strong>${e(c.name)}</strong><small>${e(c.location)} ${c.localOnly ? "・端末のみ" : ""}</small></span></a></td></tr>`;
                }).join("")}</tbody></table></div><div class="row pager"><small>${page} / ${Math.ceil(rows.length / 25)} ページ</small><div><button id="prev" ${page === 1 ? "disabled" : ""}>前へ</button> <button id="next" ${page * 25 >= rows.length ? "disabled" : ""}>次へ</button></div></div>`
            : `<div class="empty"><p>${query ? "一致する顧客がありません。" : "点検する顧客を追加してください。"}</p></div>`;
        const prev = main.querySelector("#prev"),
            next = main.querySelector("#next");
        if (prev)
            prev.onclick = () => {
                page--;
                draw();
            };
        if (next)
            next.onclick = () => {
                page++;
                draw();
            };
    };
    input.oninput = () => {
        search = input.value;
        page = 1;
        draw();
    };
    order.onchange = () => {
        sort = order.value;
        page = 1;
        draw();
    };
    draw();
    if (lastCustomer)
        main.querySelector("#c-" + CSS.escape(lastCustomer))?.scrollIntoView({
            block: "nearest",
        });
}
async function render(cached = false) {
    if (!user || locked) return;
    const rev = ++revision;
    const save = persist;
    persist = null;
    await save?.();
    if (rev !== revision) return;
    const [view, id, doc, kind, mode] = (location.hash.replace(/^#\/?/, "") || "home").split("/");
    const viewScope = scope;
    const viewContext = Object.create(ctx, {
        scope: { get: () => viewScope },
        setPersist: {
            value: (fn) => {
                if (rev === revision) persist = fn;
            },
        },
    });
    const section = ["home", "office", "profile"].includes(view) ? view : "customers";
    chrome(section);
    const main = document.querySelector("#content");
    const title = view === "customer" && Object.hasOwn(names, doc)
        ? `${names[doc]}一覧`
        : { home: "メニュー", office: "管理者メニュー", profile: "プロフィール", report: "報告書", share: "共有・引継ぎ", customer: "顧客情報", edit: "顧客設定", new: "顧客登録" }[view] || "顧客一覧";
    document.title = `${title} | 保安点検`;
    try {
        if (view === "home") homePage(main);
        else if (view === "customer") {
            lastCustomer = id;
            await customerPage(viewContext, main, id, doc);
        } else if (view === "edit" || view === "new") {
            await customerForm(viewContext, main, id, view === "new", doc);
            showCustomerFormNotice();
        } else if (view === "report")
            await reportPage(viewContext, main, id, doc, kind, mode);
        else if (view === "share") await sharingPage(viewContext, main, id);
        else if (view === "office") await officePage(viewContext, main);
        else if (view === "profile") await profilePage(viewContext, main);
        else await list(main, cached === true);
    } catch (err) {
        if (rev === revision && !locked) {
            main.innerHTML = `<section class="panel"><h2>画面を開けませんでした</h2><p>${e(err.message)}</p><a href="#/customers">顧客一覧へ</a></section>`;
        }
    }
}
window.addEventListener("hashchange", render);
window.addEventListener("unhandledrejection", (ev) => {
    ev.preventDefault();
    message(ev.reason?.message || "操作に失敗しました。再度お試しください。");
});
window.addEventListener("storage", (ev) => {
    if (ev.key === "inspection.access.changed" && accountIsCurrent(ev.newValue))
        updateOpenView(ev.newValue);
    if (ev.key === "inspection.active.v1" && scope && ev.newValue !== scope) {
        clearUser();
        loginScreen();
    }
});
async function connectivity() {
    afterReconnect = true;
    network(navigator.onLine);
    if (!navigator.onLine) return;
    if (localStorage.getItem("inspection.logout.pending")) {
        try {
            await flushLogout();
        } catch {
            network(false);
        }
    }
    await checkPermissions();
}

async function checkPermissions(checkReports = true) {
    const current = scope;
    if (!navigator.onLine || !accountIsCurrent(current) || !user || locked || reconnecting === current) return;
    reconnecting = current;
    try {
        const initialRoute = location.hash;
        const permissions = await refresh(true, checkReports);
        if (!permissions || !accountIsCurrent(current) || locked || initialRoute !== location.hash) return;
        await updateOpenView(current, permissions);
    } catch {
        network(false);
    } finally {
        if (reconnecting === current) reconnecting = false;
    }
}
async function updateOpenView(current, permissions) {
    if (!accountIsCurrent(current) || !user || locked) return;
    const initialRoute = location.hash;
    const [screen, id, reportId, kind, mode] = initialRoute.slice(2).split("/");
    if (!permissions && (screen === "customers" && app.querySelector(".shell") ||
        screen === "office" && app.querySelector('[data-tab="reports"][aria-pressed="true"]'))) {
        await render(true);
        return;
    }
    if (screen === "office") {
        const peek = app.querySelector(".report-peek[open]");
        if (!peek?.dataset?.customerId || !permissions) return;
        const { customerId, reportId: peekReportId } = peek.dataset;
        const customers = await device.read(current, "inventory");
        if (!peek.isConnected || !peek.open || !accountIsCurrent(current) || location.hash !== initialRoute) return;
        const role = customers?.find((site) => site.id === customerId)?.role;
        const grant = permissions.get(customerId);
        if ((customers && !role) || (grant && !grant.ids.includes(peekReportId)) ||
            (role === "viewer" && peek.querySelector("[data-report-edit], form.report-body"))) {
            persist = null;
            if (dialog.open) dialog.close("cancel");
            dialog.replaceChildren();
            peek.close();
            await render(true);
        }
        return;
    }
    if (!id || !["customer", "edit", "share", "report"].includes(screen)) return;
    const customers = await device.read(current, "inventory");
    const role = customers?.find((site) => site.id === id)?.role;
    if (!role) {
        const parent = await device.read(current, "customer:" + id);
        if (!parent?.localOnly && initialRoute === location.hash) showRevocation(current, [id]);
        return;
    }
    const grant = permissions?.get(id);
    const main = app.querySelector("#content");
    const missingReport = screen === "report" && mode !== "new" && grant &&
        ["monthly", "annual"].includes(kind) && !grant.ids.includes(reportId);
    const pending = missingReport && await device.read(current, "draft:" + reportId);
    const canNoLongerEdit =
        (["share", "edit"].includes(screen) && role !== "manager" && main?.querySelector("form")) ||
        (screen === "report" && role === "viewer" && main?.querySelector('button[type="submit"], [data-report-edit]')) ||
        (screen === "customer" && role === "viewer" && main?.querySelector("[data-add]"));
    if (accountIsCurrent(current) && initialRoute === location.hash &&
        ((missingReport && pending?.version !== 0) || canNoLongerEdit)) {
        persist = null;
        await render();
    }
}
window.addEventListener("offline", connectivity);
window.addEventListener("online", connectivity);
document.addEventListener("visibilitychange", () => {
    if (document.visibilityState === "visible") checkPermissions();
});
window.addEventListener("pageshow", (event) => {
    if (event.persisted) checkPermissions();
});
setInterval(() => {
    if (document.visibilityState === "visible") checkPermissions(false);
}, 60000);
let warned = false;
setInterval(() => {
    if (
        !user ||
        locked ||
        !navigator.onLine ||
        !reachable ||
        afterReconnect ||
        Date.now() / 1000 < expires
    )
        return;
    const idle = Date.now() - lastActivity;
    if (idle >= 1800000) {
        lock();
        warned = false;
    } else if (idle >= 1740000 && !warned) {
        warned = true;
        notice("まもなく一時保存して画面をロックします。");
    } else if (idle < 1740000) warned = false;
}, 10000);
async function start() {
    if ("serviceWorker" in navigator)
        navigator.serviceWorker
            .register("/sw.js")
            .catch(() =>
                notice("この端末ではオフライン起動を利用できません。"),
            );
    const isFirstLogin = location.pathname.replace(/\/$/, "") === "/first-login";
    if (!isFirstLogin && navigator.onLine && localStorage.getItem("inspection.logout.pending")) {
        try {
            await flushLogout();
        } catch {
            network(false);
        }
    }
    cachedCatalog = await fetch("/inspection-fields.json").then((r) =>
        r.json(),
    );
    if (isFirstLogin) {
        firstLoginScreen();
        return;
    }
    scope = device.activeScope();
    if (scope) {
        const state = await device.read(scope, "identity");
        user = state?.user;
        expires = state?.expires || 0;
        lastActivity = Number(
            sessionStorage.getItem(storageKey(scope)) || Date.now(),
        );
    }
    if (navigator.onLine && !localStorage.getItem("inspection.signedout")) {
        try {
            const result = await api("session");
            await identify(result);
        } catch (err) {
            if (err.status && err.status < 500) {
                if (!locked) loginScreen(Boolean(user));
                return;
            }
        }
    }
    if (user) await render();
    else loginScreen();
}
start().catch((err) => {
    document.querySelector("#app").textContent =
        "起動できません。オンラインで開き直してください。 " + err.message;
});
