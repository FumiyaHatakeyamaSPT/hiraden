import { reportPage } from "./editor.js";

const profileFields = {
    business: "事業名",
    affiliation: "所属団体",
};
function online() {
    if (!navigator.onLine) throw new Error("オンラインで利用できる画面です。");
}
async function profilePage(c, main) {
    const u = c.user;
    const fields = [
        ["氏名", u.name],
        ["ログインID", u.login_id],
        ...Object.entries(profileFields).map(([key, label]) => [label, u.profile?.[key]]),
    ];
    main.innerHTML = `<div class="heading"><h1>プロフィール</h1><button id="logout">ログアウト</button></div>
        <section class="panel"><h2>アカウント・点検者情報</h2><p class="muted">情報の変更は会社管理者に依頼してください。</p>
        <dl class="grid profile-summary">${fields.map(([label, value]) => `<div><dt>${label}</dt><dd${value ? "" : ' class="is-empty"'}>${c.e(value || "未設定")}</dd></div>`).join("")}</dl></section>
        <section class="panel"><h2>ログインと通知</h2><p>通知先　${c.e(u.email)}</p><div class="actions"><button id="email">通知先を変更</button><button id="pass">パスワードを変更</button>${!u.mfa ? '<button id="mfa">二段階認証を設定</button>' : '<span class="tag done">二段階認証は有効です</span>'}</div></section>`;
    main.querySelector("#logout").onclick = c.logout;
    main.querySelector("#email").onclick = () => emailChange(c, u);
    main.querySelector("#pass").onclick = async () => {
        const data = await c.ask(
            "パスワードを変更",
            c.field("現在のパスワード", "current", "", "password", "required") +
                c.field(
                    "新しいパスワード",
                    "password",
                    "",
                    "password",
                    'required minlength="8"',
                ),
            "変更する",
        );
        if (data) {
            await c.api("password", "POST", data);
            c.notice("パスワードを変更しました。");
        }
    };
    if (main.querySelector("#mfa"))
        main.querySelector("#mfa").onclick = async () => {
            online();
            const data = await c.ask(
                "二段階認証の設定",
                c.field(
                    "現在のパスワード",
                    "password",
                    "",
                    "password",
                    'required autocomplete="current-password"',
                ),
                "認証用キーを発行",
            );
            if (!data) return;
            const { secret } = await c.api(
                "accounts/" + u.id + "/mfa",
                "POST",
                data,
            );
            const setupFields =
                `<p>認証アプリにこのキーを入力してください。</p><p>${c.e(secret)}</p>` +
                    c.field(
                        "アプリに表示された6桁のコード",
                        "code",
                        "",
                        "text",
                        'required inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}"',
                    );
            let error = "";
            for (;;) {
                const code = await c.ask("認証アプリに登録", error + setupFields, "有効にする", "キャンセル");
                if (!code) return;
                try {
                    await c.api("accounts/" + u.id + "/mfa", "POST", { ...data, ...code });
                    break;
                } catch (err) {
                    if (err.status !== 422) throw err;
                    error = `<p role="alert">${c.e(err.message)}</p>`;
                }
            }
            await c.setUser((await c.api("session")).user);
            await c.render();
        };
}
async function emailChange(c, u) {
    const data = await c.ask(
        "通知先メールを変更",
        c.field("新しいメールアドレス", "email", "", "email", "required"),
        "確認コードを送る",
    );
    if (!data) return;
    await c.api("accounts/" + u.id + "/email", "POST", data);
    const self = u.id === c.user.id;
    const title = self ? "新しい通知先を確認" : u.name + " の新しい通知先を確認";
    const fields =
        c.field(
            data.email + " に届いた6桁のコード",
            "code",
            "",
            "text",
            'required inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}"',
        ) + c.field(
            self ? "現在のパスワード" : "管理者ご自身の現在のパスワード",
            "current_password",
            "",
            "password",
            'required autocomplete="current-password" maxlength="255"',
        );
    let error = "";
    for (;;) {
        const verify = await c.ask(title, error + fields, "変更を確定", "キャンセル");
        if (!verify) return;
        try {
            await c.api("email/email", "POST", { login_id: u.login_id, ...verify });
            break;
        } catch (err) {
            if (err.status !== 422) throw err;
            error = `<p role="alert">${c.e(err.message)}</p>`;
        }
    }
    await c.setUser((await c.api("session")).user);
    c.notice("通知先を変更しました。");
    await c.render();
}
async function sharingPage(c, main, id) {
    online();
    const b = await c.bundle(id);
    const customer = b.customer;
    const base = "customers/" + id + "/";
    const people = await c.api(base + "people");
    main.innerHTML = `<a href="#/customer/${id}">‹ ${c.e(customer.name)}</a><div class="heading"><h1>担当・共有・引継ぎ</h1></div><section class="panel"><h2>担当者と共有先</h2><p>社外の閲覧者は過去と今後の報告書を閲覧でき、記入者は入力もできます。請求書・領収書は共有対象外です。</p>${people.assigned.map((p) => `<div class="row"><span>${c.e(p.company)}　${c.e(p.name)} <small>${c.e(p.login_id)}</small></span><span>${{ manager: "顧客管理者", editor: "記入者", viewer: "閲覧者" }[p.role]} <button data-remove="${c.e(p.login_id)}">解除</button></span></div>`).join("")}<hr class="separator"><form id="find">${c.field("相手のログインID", "login_id", "", "text", 'list="history" required')}<datalist id="history">${people.connections.map((p) => `<option value="${c.e(p.login_id)}">${c.e(p.company)}　${c.e(p.name)}</option>`).join("")}</datalist><button>相手を確認</button></form><div id="match"></div></section>`;
    main.querySelectorAll("[data-remove]").forEach(
        (el) =>
            (el.onclick = async () => {
                if (
                    await c.ask(
                        "担当・共有の解除",
                        `<p>${c.e(el.dataset.remove)} のこの顧客への付与を解除します。</p>`,
                        "解除する",
                    )
                ) {
                    await c.api(base + "people", "POST", {
                        login_id: el.dataset.remove,
                        role: "remove",
                    });
                    await c.render();
                }
            }),
    );
    main.querySelector("#find").onsubmit = async (ev) => {
        ev.preventDefault();
        const login = new FormData(ev.target).get("login_id");
        const { match } = await c.api(
            base + "people?login_id=" + encodeURIComponent(login),
        );
        const area = main.querySelector("#match");
        if (!match) {
            area.textContent =
                "有効な利用者が見つかりません。ログインIDを確認してください。";
            return;
        }
        const ext = match.company_id !== c.user.company_id;
        area.innerHTML = `<p><strong>${c.e(match.company)}　${c.e(match.name)}</strong>　${c.e(match.login_id)}</p><div class="form-row"><label>付与する権限<select><option value="viewer">閲覧者</option><option value="editor">記入者</option>${ext ? "" : '<option value="manager">顧客管理者</option>'}</select></label><button data-assign>${ext ? "共有を開始" : "担当を設定"}</button></div>${
            ext && c.user.admin
                ? `<hr class="separator"><h2>顧客を会社間で引き継ぐ</h2><p>承認時のデータを相手の会社に複製します。元の顧客に対する社外共有はすべて解除されます。</p><fieldset><legend>引継ぎ対象</legend><label class="inline"><input type="checkbox" checked disabled>顧客の基本情報（必須）</label>${[
                      ["equipment", "設備情報"],
                      ["reports", "完了した報告書"],
                      ["invoice", "請求書"],
                      ["receipt", "領収書"],
                  ]
                      .map(
                          ([k, l]) =>
                              `<label class="inline"><input type="checkbox" value="${k}" name="category">${l}</label>`,
                      )
                      .join(
                          "",
                      )}</fieldset><button data-transfer>引継ぎを申請</button>`
                : ""
        }`;
        area.querySelector("[data-assign]").onclick = async () => {
            await c.api(base + "people", "POST", {
                login_id: match.login_id,
                role: area.querySelector("select").value,
            });
            c.notice("権限を設定しました。");
            await c.render();
        };
        if (area.querySelector("[data-transfer]"))
            area.querySelector("[data-transfer]").onclick = async () => {
                const cats = [
                    "basic",
                    ...[
                        ...area.querySelectorAll("[name=category]:checked"),
                    ].flatMap((x) =>
                        x.value === "reports"
                            ? ["monthly", "annual"]
                            : [x.value],
                    ),
                ];
                await c.api(base + "transfers", "POST", {
                    login_id: match.login_id,
                    categories: cats,
                });
                c.notice("引継ぎを申請しました。");
                c.go("office");
            };
    };
}
let tab = "reports",
    filters = {
        kind: "monthly",
        customer: "",
        person: "",
        from: "",
        to: "",
        page: 1,
    };
const emptyInvoiceFilters = () => ({ customer: "", person: "", page: 1 });
let invoiceView = "documents";
let invoiceFilters = {
    documents: emptyInvoiceFilters(),
    settings: emptyInvoiceFilters(),
};

function reportResultsTable(c, data) {
    const reports = data.rows.data;
    if (!reports.length) return "<p>条件に合う報告書はありません。</p>";

    const monthly = reports[0].kind === "monthly";
    const columns = Object.entries(data.columns ?? {});
    const fixedLabels = ["顧客名", "点検日", "状態", "点検者", "更新者"];
    const equipmentColumn = columns.findIndex(([key]) => key === "equipment");
    const transformerFields = monthly ? c.catalog.transformer.fields : [];
    const transformerCount = monthly ? Math.max(...reports.map((report) => report.values?.equipment?.length ?? 0)) : 0;
    const transformerNumbers = Array.from({ length: transformerCount }, (_, index) => index + 1);
    const transformerLabels = ["設備名・型式・製造番号", ...transformerFields.map(({ label, unit }) => unit ? `${label}（${unit}）` : label)];
    const fixedHeader = (label) => `<th scope="col"${transformerCount ? ' rowspan="2"' : ""}>${c.e(label)}</th>`;
    const header = [
        ...fixedLabels.map(fixedHeader),
        ...columns.map(([key, label]) => monthly && key === "equipment"
            ? transformerNumbers.map((number) => `<th scope="colgroup" class="report-transformer-group" colspan="${transformerLabels.length}"><span>${c.e(label)} ${number}台目</span></th>`).join("")
            : fixedHeader(label)),
    ].join("");
    const measurementHeaders = transformerNumbers.map(() => transformerLabels.map((label) => `<th scope="col">${c.e(label)}</th>`).join("")).join("");
    const columnGroups = transformerCount ? `<colgroup span="${fixedLabels.length + equipmentColumn}"></colgroup>
        ${transformerNumbers.map(() => `<colgroup span="${transformerLabels.length}"></colgroup>`).join("")}
        <colgroup span="${columns.length - equipmentColumn - 1}"></colgroup>` : "";
    const cell = (value) => {
        if (Array.isArray(value)) {
            return `<ul class="report-table-readings">${value.map(({ title, readings }) => `
                <li>${title ? `<strong>${c.e(title)}</strong>` : ""}
                    <dl>${readings.map(({ label, value }) => `<div><dt>${c.e(label)}</dt><dd>${c.e(value)}</dd></div>`).join("")}</dl>
                </li>`).join("")}</ul>`;
        }
        return `<span class="report-cell-text">${c.e(value ?? "—")}</span>`;
    };
    const transformerCells = (equipment) => transformerNumbers.map((number) => {
        const transformer = equipment?.[number - 1];
        const readings = new Map((transformer?.readings ?? []).map(({ key, value }) => [key, value]));
        return `<td>${cell(transformer?.title)}</td>${transformerFields.map(({ key }) => `<td>${cell(readings.get(key))}</td>`).join("")}`;
    }).join("");
    return `<p class="report-results-hint muted" id="report-scroll-hint">横にスクロールすると、点検項目を確認できます。</p>
        <div class="table-scroll report-results" tabindex="0" role="region" aria-labelledby="report-results-title" aria-describedby="report-scroll-hint">
            <table aria-label="報告書一覧">
                ${columnGroups}
                <thead><tr>${header}</tr>${transformerCount ? `<tr>${measurementHeaders}</tr>` : ""}</thead>
                <tbody>${reports.map((report) => `<tr>
                    <td><a class="report-cell-text" href="#/report/${c.e(report.customer_id)}/${c.e(report.id)}/${c.e(report.kind)}" aria-haspopup="dialog" aria-label="${c.e(report.customer)} ${c.e(report.date)}の報告書">${c.e(report.customer)}</a></td>
                    <td>${cell(report.date)}</td>
                    <td><span class="tag ${report.complete ? "done" : "pending"}">${report.complete ? "完了" : "未完了"}</span></td>
                    <td>${cell(report.inspector)}</td><td>${cell(report.editor)}</td>
                    ${columns.map(([key]) => monthly && key === "equipment" ? transformerCells(report.values?.equipment) : `<td>${cell(report.values?.[key])}</td>`).join("")}
                </tr>`).join("")}</tbody>
            </table>
        </div>`;
}

async function showReportPeek(c, area, link, refreshResults) {
    const [, customerId, reportId, kind] = link.hash.slice(2).split("/");
    const dialog = area.ownerDocument.createElement("dialog");
    dialog.className = "report-peek";
    dialog.dataset.customerId = customerId;
    dialog.dataset.reportId = reportId;
    dialog.setAttribute("aria-label", link.getAttribute("aria-label"));
    dialog.innerHTML = `<div class="report-peek-bar"><span class="report-peek-status" role="status"></span><button type="button" autofocus>閉じる</button></div>
        <div class="report-peek-content"></div>`;
    const currentLink = () => [...area.querySelectorAll('.report-results tbody a')].find((entry) => entry.hash === link.hash);
    const content = dialog.querySelector(".report-peek-content");
    const status = dialog.querySelector(".report-peek-status");
    const closeButton = dialog.querySelector("button");
    let saveDraft = null, transitioning = false;
    const isOpen = () => dialog.isConnected && dialog.open;
    const setPersist = (fn) => {
        if (!isOpen()) return;
        saveDraft = fn;
        c.setPersist(fn);
    };
    const panelContext = Object.create(c, { setPersist: { value: setPersist } });

    async function showMode(mode, registeredBundle) {
        const page = area.ownerDocument.createElement("div");
        page.innerHTML = '<p role="status">報告書を読み込んでいます…</p>';
        content.replaceChildren(page);
        content.scrollTop = 0;
        try {
            if (!registeredBundle) online();
            await reportPage(panelContext, page, customerId, reportId, kind, mode, {
                peek: true,
                registeredBundle,
                async onSaved(updated) {
                    if (!isOpen()) return;
                    status.textContent = "オンライン登録が完了しました。";
                    await showMode("view", updated);
                    if (!isOpen()) return;
                    try {
                        await refreshResults();
                        if (isOpen()) currentLink()?.closest("tr").classList.add("is-peeked");
                    } catch {
                        status.textContent = "登録しました。検索結果を更新できませんでした。";
                    }
                },
            });
            if (isOpen() && (transitioning || registeredBundle)) {
                (page.querySelector("[data-report-view], [data-report-edit]") ?? closeButton).focus();
            }
        } catch (err) {
            if (isOpen()) page.innerHTML = `<p role="alert">${c.e(c.online ? err.message : "報告書はオンラインで開いてください。")}</p>`;
        }
    }

    async function leaveMode(nextMode) {
        if (transitioning || !isOpen() || content.querySelector("form.report-body[inert]")) return;
        transitioning = true;
        try {
            if (nextMode) online();
            await saveDraft?.();
            if (!isOpen()) return;
            setPersist(null);
            if (nextMode) {
                status.textContent = "";
                await showMode(nextMode);
            } else {
                dialog.close();
            }
        } catch (err) {
            c.message(err.message);
        } finally {
            transitioning = false;
        }
    }

    closeButton.onclick = () => leaveMode();
    dialog.oncancel = (event) => {
        event.preventDefault();
        void leaveMode();
    };
    dialog.onclick = (event) => {
        if (event.target === dialog) void leaveMode();
        else if (event.target.closest("[data-report-edit]")) void leaveMode("edit");
        else if (event.target.closest("[data-report-view]")) void leaveMode("view");
    };
    dialog.onclose = () => {
        dialog.remove();
        const entry = currentLink();
        entry?.closest("tr").classList.remove("is-peeked");
        (entry ?? area.querySelector(".report-results") ?? area.querySelector("#report-results-title"))?.focus({ preventScroll: true });
    };
    dialog.addEventListener("connectionchange", () => {
        content.firstElementChild?.dispatchEvent(new Event("connectionchange"));
    });
    area.append(dialog);
    link.closest("tr").classList.add("is-peeked");
    dialog.showModal();
    await showMode("view");
}

async function officeInvoices(c, area) {
    const view = invoiceView;
    const settings = view === "settings";
    const current = invoiceFilters[view];
    const endpoint = settings ? "office/billing-settings" : "office/invoices";
    const fetchRows = () => c.api(endpoint + "?" + new URLSearchParams(current));
    let page = await fetchRows();
    if (!area.isConnected) return;
    if (page.current_page > page.last_page) {
        current.page = page.last_page;
        page = await fetchRows();
        if (!area.isConnected) return;
    }
    const billingFields = {
        addressee: "宛名", issuer: "請求者", address: "請求者住所", bank: "振込先", deadline: "支払期限",
    };
    const columns = settings
        ? ["顧客名", "担当者", ...Object.values(billingFields)]
        : ["顧客名", "請求日", "件名", "合計金額", "更新者", "PDF"];
    const rows = page.data.map((row) => {
        if (settings) {
            const link = `<a href="#/edit/${c.e(row.id)}/billing">${c.e(row.name)}</a>`;
            return `<tr><td>${link}</td><td>${c.e(row.people.join("、") || "—")}</td>
                ${Object.keys(billingFields).map((key) => `<td>${c.e(row.billing[key] || "—")}</td>`).join("")}</tr>`;
        }
        const subject = row.subject || "請求書";
        const [integer, decimal] = row.total.split(".");
        const amount = BigInt(integer).toLocaleString("ja-JP") + (decimal ? "." + decimal : "");
        return `<tr><td>${c.e(row.customer)}</td><td class="invoice-date">${c.e(row.date)}</td>
            <td><a href="#/report/${c.e(row.customer_id)}/${c.e(row.id)}/invoice">${c.e(subject)}</a></td>
            <td class="invoice-amount">${c.e(amount)} 円</td><td>${c.e(row.editor)}</td>
            <td><a class="btn" href="/api/reports/${c.e(row.id)}/pdf/main" target="_blank" rel="noopener" aria-label="PDFを開く ${c.e(row.customer)} ${c.e(row.date)} ${c.e(subject)}">PDFを開く</a></td></tr>`;
    }).join("");
    area.innerHTML = `<div class="tabs office-invoice-tabs" role="group" aria-label="請求書メニュー">
        <button type="button" data-invoice-view="documents" aria-pressed="${!settings}">請求書一覧</button>
        <button type="button" data-invoice-view="settings" aria-pressed="${settings}">請求設定</button>
        </div><form class="panel"><h2>${settings ? "請求設定を検索" : "請求書を検索"}</h2>
        <div class="grid">${c.field("顧客名", "customer", current.customer)}${c.field(settings ? "担当者" : "更新者", "person", current.person)}</div>
        <button class="primary">検索</button></form>
        <section class="panel"><h2>${settings ? "顧客別の請求設定" : "請求書一覧"}　${page.total} 件</h2>
        ${rows ? `<div class="table-scroll office-invoice-table" tabindex="0" role="region" aria-label="${settings ? "顧客別の請求設定" : "請求書一覧"}">
        <table><thead><tr>${columns.map((column) => `<th scope="col">${column}</th>`).join("")}</tr></thead><tbody>${rows}</tbody></table></div>` : `<p>条件に合う${settings ? "顧客" : "請求書"}はありません。</p>`}
        <div class="actions pager"><button id="invoice-prev" ${page.current_page <= 1 ? "disabled" : ""}>前へ</button>
        <small>${page.current_page} / ${page.last_page}</small><button id="invoice-next" ${page.current_page >= page.last_page ? "disabled" : ""}>次へ</button></div></section>`;
    area.querySelectorAll("[data-invoice-view]").forEach((button) => {
        button.onclick = () => {
            if (button.dataset.invoiceView === invoiceView) return;
            invoiceView = button.dataset.invoiceView;
            c.render();
        };
    });
    area.querySelector("form").onsubmit = (event) => {
        event.preventDefault();
        invoiceFilters[view] = { ...Object.fromEntries(new FormData(event.currentTarget)), page: 1 };
        c.render();
    };
    area.querySelector("#invoice-prev").onclick = () => { current.page--; c.render(); };
    area.querySelector("#invoice-next").onclick = () => { current.page++; c.render(); };
}

async function officePage(c, main) {
    online();
    if (!c.user.admin) throw new Error("会社管理者が利用できる画面です。");
    main.innerHTML = `<div class="heading"><h1>管理者メニュー</h1></div><div class="tabs">${Object.entries(
        {
            reports: "報告管理",
            invoices: "請求書",
            accounts: "社員管理",
            transfers: "顧客引継ぎ",
            archive: "アーカイブ",
        },
    )
        .map(
            ([k, v]) =>
                `<button data-tab="${k}" aria-pressed="${k === tab}" aria-controls="office-body">${v}</button>`,
        )
        .join("")}</div><div id="office-body"></div>`;
    main.querySelectorAll("[data-tab]").forEach(
        (b) =>
            (b.onclick = () => {
                tab = b.dataset.tab;
                c.render();
            }),
    );
    const area = main.querySelector("#office-body");
    if (tab === "reports") {
        const fetchReports = () => c.api("reports?" + new URLSearchParams(filters));
        let data = await fetchReports();
        area.innerHTML = `<form class="panel"><h2>報告書を検索</h2><div class="grid"><label>報告書種別<select name="kind"><option value="monthly">月次報告書</option><option value="annual" ${filters.kind === "annual" ? "selected" : ""}>年次報告書</option></select></label>${c.field("顧客名", "customer", filters.customer)}${c.field("更新者", "person", filters.person)}${c.field("開始日", "from", filters.from, "date")}${c.field("終了日", "to", filters.to, "date")}</div><button class="primary">検索</button></form>
            <section class="panel"><div class="row"><h2 id="report-results-title" tabindex="-1"></h2><button id="csv">CSV出力</button></div>
            <div id="report-results-table"></div>
            <div class="actions"><button id="prev">前へ</button><small id="report-results-page"></small><button id="next">次へ</button></div></section>`;
        const results = area.querySelector("#report-results-table");
        function showResults() {
            const { scrollLeft = 0, scrollTop = 0 } = results.querySelector(".report-results") ?? {};
            results.innerHTML = reportResultsTable(c, data);
            const scroller = results.querySelector(".report-results");
            if (scroller) scroller.scrollTo(scrollLeft, scrollTop);
            area.querySelector("#report-results-title").textContent = `検索結果　${data.filtered} 件`;
            area.querySelector("#report-results-page").textContent = `${data.rows.current_page} / ${data.rows.last_page}`;
            area.querySelector("#prev").disabled = data.rows.current_page <= 1;
            area.querySelector("#next").disabled = data.rows.current_page >= data.rows.last_page;
        }
        async function refreshResults() {
            let updated = await fetchReports();
            if (!area.isConnected) return;
            if (updated.rows.current_page > updated.rows.last_page) {
                filters.page = updated.rows.last_page;
                updated = await fetchReports();
            }
            if (!area.isConnected) return;
            data = updated;
            showResults();
        }
        showResults();
        results.addEventListener("click", (event) => {
            if (event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            const link = event.target.closest("tr")?.querySelector("a");
            if (!link) return;
            if (!event.target.closest("a") && window.getSelection()?.toString()) return;
            event.preventDefault();
            if (!area.querySelector(".report-peek[open]")) void showReportPeek(c, area, link, refreshResults);
        });
        main.addEventListener("connectionchange", () => {
            const peek = area.querySelector(".report-peek[open]");
            if (!peek) return;
            if (!c.online && peek.querySelector("div.report-body")) peek.close();
            else peek.dispatchEvent(new Event("connectionchange"));
        });
        area.querySelector("form").onsubmit = (ev) => {
            ev.preventDefault();
            filters = {
                ...Object.fromEntries(new FormData(ev.target)),
                page: 1,
            };
            c.render();
        };
        area.querySelector("#prev").onclick = () => {
            filters.page--;
            c.render();
        };
        area.querySelector("#next").onclick = () => {
            filters.page++;
            c.render();
        };
        area.querySelector("#csv").onclick = async () => {
            const result = await c.ask(
                "CSV出力の範囲",
                `<label class="inline"><input type="radio" name="scope" value="filtered" checked>現在の検索条件で出力（${data.filtered}件）</label><label class="inline"><input type="radio" name="scope" value="all">管理対象の全件を出力（${data.all}件）</label>`,
                "出力する",
            );
            if (result) {
                const link = document.createElement("a");
                link.href = await c.binary(
                    "reports?" +
                        new URLSearchParams({
                            ...filters,
                            ...result,
                            csv: 1,
                            count:
                                result.scope === "all"
                                    ? data.all
                                    : data.filtered,
                        }),
                );
                link.download = "reports.csv";
                link.click();
            }
        };
    } else if (tab === "invoices") {
        await officeInvoices(c, area);
    } else if (tab === "accounts") {
        const users = await c.api("accounts");
        area.innerHTML = `<section class="panel"><div class="row"><h2>自社の利用者</h2><button id="new-account">利用者を追加</button></div>${users.map((u) => `<div class="row"><span>${c.e(u.name)}　<small>${c.e(u.login_id)}</small></span><span>${u.admin ? "会社管理者" : "一般利用者"}　${!u.active ? "停止中" : u.password_setup_required ? "初回設定待ち" : "有効"} <button data-user="${u.id}">管理</button></span></div>`).join("")}</section>`;
        area.querySelector("#new-account").onclick = async () => {
            const data = await c.ask(
                "利用者を追加",
                c.field("氏名", "name", "", "text", "required") +
                    c.field("通知先メール", "email", "", "email", "required") +
                    c.field("ログインID（空欄で自動発行）", "login_id") +
                    '<label class="inline"><input type="checkbox" name="admin" value="1">会社管理者</label>',
                "登録して案内を送る",
            );
            if (data) {
                await c.api("accounts", "POST", data);
                await c.render();
            }
        };
        area.querySelectorAll("[data-user]").forEach(
            (b) =>
                (b.onclick = async () => {
                    const u = users.find(
                        (x) => x.id === Number(b.dataset.user),
                    );
                    const data = await c.ask(
                        u.name + " の管理",
                        `<label>操作<select name="action"><option value="account">利用者情報・権限の設定</option><option value="email">通知先メールを変更</option>${u.password_setup_required ? "" : '<option value="reset">パスワード再設定案内を送る</option>'}${u.mfa && u.id !== c.user.id ? '<option value="mfa">二段階認証の解除</option>' : ""}</select></label>`,
                        "次へ",
                    );
                    if (!data) return;
                    if (data.action === "email") await emailChange(c, u);
                    if (data.action === "reset") {
                        const reset = await c.api("reset", "POST", { login_id: u.login_id });
                        c.notice(`再設定を受け付けました。同じログインIDへの再送は${reset.resend_interval_seconds}秒間隔です。`);
                    }
                    if (data.action === "account") {
                        const update = await c.ask(
                            "利用者設定",
                            c.field(
                                "氏名",
                                "name",
                                u.name,
                                "text",
                                "required",
                            ) +
                                c.field(
                                    "ログインID",
                                    "login_id",
                                    u.login_id,
                                    "text",
                                    'required maxlength="80"',
                                ) +
                                Object.entries(profileFields).map(([key, label]) =>
                                    c.field(label, key, u.profile?.[key], "text", 'maxlength="255"'),
                                ).join("") +
                                `<label class="inline"><input type="checkbox" name="admin" ${u.admin ? "checked" : ""}>会社管理者</label><label class="inline"><input type="checkbox" name="active" ${u.active ? "checked" : ""}>利用を許可</label>`,
                            "更新",
                        );
                        if (update) {
                            const { name, login_id, admin, active, ...profile } = update;
                            await c.api("accounts/" + u.id, "PATCH", {
                                name, login_id, profile,
                                admin: !!admin,
                                active: !!active,
                            });
                            if (u.id === c.user.id) await c.setUser((await c.api("session")).user);
                            await c.render();
                        }
                    }
                    if (data.action === "mfa") {
                        const m = await c.ask(
                            "二段階認証を解除",
                            c.field(
                                "実行者のパスワード",
                                "password",
                                "",
                                "password",
                                "required",
                            ) +
                                '<label class="inline"><input type="checkbox" name="verified" required>対象者の本人確認を行いました</label>',
                            "解除する",
                        );
                        if (m) {
                            await c.api("accounts/" + u.id + "/mfa", "POST", {
                                ...m,
                                verified: true,
                                action: "disable",
                            });
                            c.notice("二段階認証を解除しました。");
                            await c.render();
                        }
                    }
                }),
        );
    } else if (tab === "transfers") {
        const transfers = await c.api("transfers");
        const recordedName = (name) => c.e(name ?? "（当時の記録なし）");
        area.innerHTML = `<section class="panel"><h2>顧客引継ぎ</h2>${transfers.map((t) => `<div class="panel"><strong>${recordedName(t.customer_name)}　${recordedName(t.source)} → ${recordedName(t.target)}</strong><p>引継ぎ先担当　${recordedName(t.recipient_name)}<br>対象　${[...new Set(JSON.parse(t.categories).map((k) => ({ basic: "基本情報", equipment: "設備", monthly: "報告書", annual: "報告書", invoice: "請求書", receipt: "領収書" })[k]))].join("・")}</p>${t.status === "pending" ? `<button data-id="${t.id}" data-action="${t.target_company === c.user.company_id ? "approve" : "cancel"}">${t.target_company === c.user.company_id ? "承認して複製" : "申請を取り消す"}</button>` : t.status === "approved" ? "引継ぎ完了" : "取消済み"}</div>`).join("") || "<p>引継ぎの申請はありません。</p>"}</section>`;
        area.querySelectorAll("[data-action]").forEach(
            (b) =>
                (b.onclick = async () => {
                    if (
                        await c.ask(
                            b.textContent,
                            "<p>選択した申請を処理します。</p>",
                            b.textContent,
                        )
                    ) {
                        await c.api("transfers/" + b.dataset.id, "POST", {
                            action: b.dataset.action,
                        });
                        await c.render();
                    }
                }),
        );
    } else {
        const data = await c.api("archive");
        const rows = [
            ...data.customers.map((i) => ({ ...i, type: "customer" })),
            ...data.reports.map((i) => ({ ...i, type: "report" })),
        ];
        area.innerHTML = `<section class="panel"><h2>アーカイブ</h2>${rows.map((r, i) => `<div class="row"><span>${c.e(r.name)}　${c.e(r.date)} ${c.e(c.names[r.kind])}</span><div><button data-i="${i}" data-action="restore">復元</button> <button class="danger" data-i="${i}" data-action="purge">完全削除</button></div></div>`).join("") || "<p>アーカイブされた顧客・書類はありません。</p>"}</section>`;
        area.querySelectorAll("[data-action]").forEach(
            (b) =>
                (b.onclick = async () => {
                    const item = rows[b.dataset.i],
                        action = b.dataset.action;
                    if (
                        action === "purge" &&
                        !(await c.ask(
                            "完全削除の確認",
                            `<p>${c.e(item.name)} ${c.e(item.date)} ${c.e(c.names[item.kind])}${item.type === "customer" ? " と関連するすべての書類を" : " を"}完全削除します。アプリから復元できません。</p>`,
                            "完全削除する",
                        ))
                    )
                        return;
                    await c.api(
                        "archive/" + item.type + "/" + item.id,
                        "POST",
                        { action },
                    );
                    await c.render();
                }),
        );
    }
}
function resetOffice() {
    tab = "reports";
    invoiceView = "documents";
    invoiceFilters = { documents: emptyInvoiceFilters(), settings: emptyInvoiceFilters() };
    filters = {
        kind: "monthly",
        customer: "",
        person: "",
        from: "",
        to: "",
        page: 1,
    };
}
export { officePage, sharingPage, profilePage, resetOffice };
