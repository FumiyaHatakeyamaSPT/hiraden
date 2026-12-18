import { setDialogContent } from "./dialog.js";
import { amount, total } from "./money.js";
function invoiceList(c, customerId, rows, registeredIds) {
    const invoices = rows.map((report) => {
        const id = c.e(report.id);
        const subject = c.e(report.fields.common_subject || "請求書");
        const draft = report.dirty ? ' <small>端末の下書き</small>' : "";
        const pdfLabel = report.dirty ? "登録済みPDFを開く" : "PDFを開く";
        const pdf = registeredIds.has(report.id)
            ? `<a class="btn" href="/api/reports/${id}/pdf/main" target="_blank" rel="noopener" aria-label="${subject}の${pdfLabel}">${pdfLabel}</a>`
            : '<span class="muted">未登録</span>';
        return `<tr><td><a href="#/report/${c.e(customerId)}/${id}/invoice">${subject}</a>${draft}</td><td>${c.e(total("invoice", report.fields.lines || []).total)} 円</td><td>${pdf}</td></tr>`;
    }).join("");
    return `<div class="table-scroll"><table><thead><tr><th scope="col">件名</th><th scope="col">合計金額</th><th scope="col">PDF</th></tr></thead><tbody>${invoices}</tbody></table></div>`;
}
const newId = () => crypto.randomUUID();
const emptySettings = () => ({
    monthly_months: [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12],
    annual_months: [],
    annual_tests: [],
    equipment: [],
    meter_method: "confirmed",
    multiplier: 1,
});
const checked = (val) => (val ? "checked" : "");
function testPoint(c, p = {}) {
    return `<div class="panel point" data-id="${c.e(p.id || newId())}"><div class="form-row"><label>分類<select name="kind">${["ground", "low", "high", "gr", "ocr", "lgr", "monitor"].map((k) => `<option value="${k}" ${k === p.kind ? "selected" : ""}>${c.e(c.catalog[k].title)}</option>`).join("")}</select></label>${c.field("箇所・用途", "name", p.name, "text", "required")}${c.field("整定値", "setting", p.setting)}${c.field("判定基準", "criterion", p.criterion)}<button type="button" data-remove>箇所を外す</button></div></div>`;
}
function monthBoxes(c, kind, values) {
    return `<fieldset><legend>${kind === "monthly" ? "月次" : "年次"}点検の対象月</legend>${Array.from({ length: 12 }, (_, i) => `<label class="inline"><input type="checkbox" name="${kind}" value="${i + 1}" ${checked(values?.includes(i + 1))}>${i + 1}月</label>`).join("")}</fieldset>`;
}
function equipRow(c, item = {}) {
    return `<div class="panel equipment" data-id="${c.e(item.id || newId())}"><div class="form-row"><label>種別<select name="type"><option value="machine">点検機器</option><option value="transformer" ${item.type === "transformer" ? "selected" : ""}>変圧器</option></select></label>${Object.entries(
        {
            name: "機器名・用途",
            model: "型式",
            serial: "製造番号",
            manufacturer: "メーカー",
            rating: "定格",
            year: "製造年",
            phase: "相数",
            capacity: "容量",
            count: "台数",
        },
    )
        .map(([key, l]) => c.field(l, key, item[key]))
        .join(
            "",
        )}<label>点検特性（1行に1項目）<textarea name="properties" placeholder="外観判定&#10;数値: 動作回数">${c.e((item.properties || []).map((p) => (p.type === "number" ? "数値: " : "") + p.name).join("\n"))}</textarea></label><button type="button" data-remove>設備を外す</button></div></div>`;
}
async function customerForm(c, main, id, isNew, section) {
    id ||= newId();
    const fromBilling = !isNew && section === "billing";
    const verified = !isNew ? (await c.bundle(id)).customer : null;
    if (verified && (verified.role !== "manager" || (fromBilling && (!verified.owned || !c.user.admin))))
        throw new Error("顧客設定を変更できる権限がありません。");
    const local = await c.device.read(c.scope, "customer:" + id);
    let base =
        local ||
        (verified
            ? verified
            : {
                  id,
                  name: "",
                  location: "",
                  settings: emptySettings(),
                  role: "manager",
                  owned: true,
                  version: 0,
                  localOnly: true,
              });
    if (base.role !== "manager")
        throw new Error("顧客設定を変更できる権限がありません。");
    const cfg = base.settings || emptySettings();
    main.innerHTML = `<a href="#/${isNew ? "customers" : "customer/" + id}">‹ ${isNew ? "顧客一覧" : "顧客情報"}</a><div class="heading"><h1>${isNew ? "顧客を追加" : "顧客設定"}</h1></div><form><section class="panel"><h2>基本情報</h2>${c.field("顧客名", "customerName", base.name, "text", 'required maxlength="255"')}${c.field("点検先の所在地（任意）", "location", base.location)}${monthBoxes(c, "monthly", cfg.monthly_months)}${monthBoxes(c, "annual", cfg.annual_months)}</section><details class="box"><summary>設備・点検条件</summary><div id="equipment">${(cfg.equipment || []).map((x) => equipRow(c, x)).join("")}</div><button type="button" id="add-equip">設備を追加</button><div class="form-row">${c.field("検針の乗数", "multiplier", cfg.multiplier ?? 1, "number", 'step="any"')}<label>使用量の計算<select name="meter_method"><option value="confirmed">確定値</option><option value="current" ${cfg.meter_method === "current" ? "selected" : ""}>現在値</option></select></label></div><fieldset><legend>年次の測定・試験対象</legend>${["ground", "low", "high", "gr", "ocr", "lgr", "monitor"].map((k) => `<label class="inline"><input type="checkbox" name="annual_tests" value="${k}" ${checked(cfg.annual_tests?.includes(k))}>${c.e(c.catalog[k].title)}</label>`).join("")}</fieldset><h3>測定箇所・設定値</h3><div id="points">${(cfg.test_points || []).map((p) => testPoint(c, p)).join("")}</div><button type="button" id="add-point">測定箇所を追加</button>
    ${Object.entries({
        report_name: "報告書の出力名",
        capacity: "設備容量",
        generator_capacity: "非常用発電機容量",
        contract_power: "契約電力",
        confirmed_day: "検針の確定日",
        standard_notes: "定型記事",
    })
        .map(([k, l]) =>
            c.field(
                l,
                k,
                cfg[k],
                [
                    "capacity",
                    "generator_capacity",
                    "contract_power",
                    "confirmed_day",
                ].includes(k)
                    ? "number"
                    : "text",
            ),
        )
        .join(
            "",
        )}</details><details class="box"><summary>請求設定</summary>${Object.entries(
        {
            addressee: "宛名",
            issuer: "請求者",
            address: "請求者住所",
            bank: "振込先",
            deadline: "支払期限",
        },
    )
        .map(([k, l]) => c.field(l, "bill_" + k, cfg.billing?.[k]))
        .join(
            "",
        )}</details><div class="actions"><button type="button" id="local">一時保存</button><button class="primary">登録・更新</button></div><div id="customer-form-notice" aria-hidden="true"></div></form>`;
    const f = main.querySelector("form");
    const returnRoute = fromBilling ? "office" : "customer/" + id;
    if (fromBilling) {
        const back = main.querySelector("a");
        back.href = "#/office";
        back.textContent = "‹ 請求設定一覧";
        const addressee = f.querySelector("[name=bill_addressee]");
        const details = addressee.closest("details");
        details.open = true;
        details.scrollIntoView({ block: "start" });
    }
    f.querySelector("#add-equip").onclick = () =>
        f
            .querySelector("#equipment")
            .insertAdjacentHTML("beforeend", equipRow(c));
    f.querySelector("#add-point").onclick = () =>
        f
            .querySelector("#points")
            .insertAdjacentHTML("beforeend", testPoint(c));
    f.onclick = (ev) => {
        if (ev.target.matches("[data-remove]")) {
            ev.target.closest(".equipment,.point").remove();
            touched = true;
        }
    };
    const read = () => {
        const values = new FormData(f);
        const settings = {
            ...cfg,
            ...Object.fromEntries(
                [
                    "multiplier",
                    "meter_method",
                    "report_name",
                    "capacity",
                    "generator_capacity",
                    "contract_power",
                    "confirmed_day",
                    "standard_notes",
                ].map((k) => [k, values.get(k)]),
            ),
            monthly_months: values.getAll("monthly").map(Number),
            annual_months: values.getAll("annual").map(Number),
            annual_tests: values.getAll("annual_tests"),
            equipment: [...f.querySelectorAll(".equipment")].map((row) => ({
                ...Object.fromEntries(
                    [...row.querySelectorAll("input,select")].map((el) => [
                        el.name,
                        el.value,
                    ]),
                ),
                id: row.dataset.id,
                properties: row
                    .querySelector("textarea")
                    .value.split(/\n/)
                    .map((s) => s.trim())
                    .filter(Boolean)
                    .map((s, i) => {
                        const old = cfg.equipment?.find(
                            (e) => e.id === row.dataset.id,
                        )?.properties?.[i];
                        return {
                            id: old?.id || newId(),
                            name: s.replace(/^数値[:：]\s*/, ""),
                            type: /^数値[:：]/.test(s) ? "number" : "choice",
                        };
                    }),
            })),
            test_points: [...f.querySelectorAll(".point")].map((row) => ({
                ...Object.fromEntries(
                    [...row.querySelectorAll("input,select")].map((el) => [
                        el.name,
                        el.value,
                    ]),
                ),
                id: row.dataset.id,
            })),
        };
        settings.annual_tests = [
            ...new Set([
                ...settings.annual_tests,
                ...settings.test_points.map((p) => p.kind),
            ]),
        ];
        if (
            isNew ||
            cfg.billing ||
            f.querySelector("[name=bill_addressee]").dataset.edited
        )
            settings.billing = Object.fromEntries(
                ["addressee", "issuer", "address", "bank", "deadline"].map(
                    (k) => [k, values.get("bill_" + k)],
                ),
            );
        return {
            name: values.get("customerName"),
            location: values.get("location"),
            settings,
        };
    };
    let touched = false;
    f.oninput = (ev) => {
        touched = true;
        if (ev.target.name?.startsWith("bill_"))
            f.querySelector("[name=bill_addressee]").dataset.edited = "1";
    };
    const stash = async () => {
        if (!touched || !main.isConnected || c.scope !== c.device.activeScope())
            return;
        const data = read();
        base = { ...base, ...data, id, token: newId(), dirty: true };
        await c.device.put(c.scope, "customer:" + id, base);
        touched = false;
    };
    c.setPersist(stash);
    f.querySelector("#local").onclick = async () => {
        if (!f.reportValidity()) return;
        touched = true;
        await stash();
        c.notice("顧客を端末に一時保存しました。", { customerDraft: true });
        c.go(returnRoute);
    };
    f.onsubmit = async (ev) => {
        ev.preventDefault();
        if (!navigator.onLine) {
            c.message(
                "オンラインで登録してください。一時保存は圏外でも利用できます。",
            );
            return;
        }
        await stash();
        const answer = await saveCustomer(c, base);
        if (answer) {
            c.setPersist(null);
            c.notice("顧客を登録しました。");
            c.go(returnRoute);
        }
    };
}
async function saveCustomer(c, base) {
    const body = {
        name: base.name,
        location: base.location,
        settings: base.settings,
        version: base.version || 0,
        token: base.token || newId(),
    };
    try {
        const res = await c.api("customers/" + base.id, "PUT", body);
        await c.refresh();
        // Keep an offline site's parent until the server list knows it owns the pending reports.
        if (!base.localOnly || (await c.device.read(c.scope, "inventory"))?.some((site) => site.id === base.id))
            await c.device.drop(c.scope, "customer:" + base.id);
        return res.customer;
    } catch (err) {
        if (err.status === 409 && err.current) {
            const values = await reconcile(c, body, err.current, [
                "name",
                "location",
                "settings",
            ]);
            if (values) {
                const updated = {
                    ...base,
                    ...values,
                    version: err.current.version,
                    token: newId(),
                };
                await c.device.put(c.scope, "customer:" + base.id, updated);
                return saveCustomer(c, updated);
            }
        } else throw err;
    }
}
async function reconcile(c, mine, theirs, keys, labels = {}) {
    const different = keys.filter(
        (k) =>
            JSON.stringify(mine[k] ?? null) !==
            JSON.stringify(theirs[k] ?? null),
    );
    const describe = (v) =>
        typeof v === "object" ? JSON.stringify(v) : String(v ?? "（空欄）");
    const result = await c.ask(
        "更新内容を選択",
        `<p>${c.e(theirs.editor || "サーバー")}　${c.e(theirs.updated_at ? c.displayTime(theirs.updated_at) : "")}</p>${different.map((k, i) => `<fieldset><legend>${c.e(labels[k] || k)}</legend><label class="inline"><input type="radio" name="f${i}" value="mine" required>端末　${c.e(describe(mine[k]))}</label><label class="inline"><input type="radio" name="f${i}" value="server">サーバー　${c.e(describe(theirs[k]))}</label></fieldset>`).join("")}`,
        "選んだ内容で登録",
    );
    if (!result) return null;
    return Object.fromEntries(
        keys.map((k) => [
            k,
            result["f" + different.indexOf(k)] === "server"
                ? theirs[k]
                : mine[k],
        ]),
    );
}
function customerDocumentRows(c, id, kind, reports, registeredIds) {
    if (!reports.length) return '<p class="muted">登録された書類はありません。</p>';
    if (kind === "invoice") return invoiceList(c, id, reports, registeredIds);
    return reports.map((report) =>
        `<div class="row"><a href="#/report/${c.e(id)}/${c.e(report.id)}/${kind}">${c.e(report.date)}　${c.e(report.fields.common_subject || c.names[kind])}</a><small>${report.dirty ? "端末に一時保存　" : ""}${report.copied ? "引継ぎ済み・閲覧専用" : report.complete ? "完了" : "未完了"}</small>${kind === "receipt" ? `<span>請求No. ${c.e(report.fields.common_reference)}　${total(kind, report.fields.lines || []).total.toLocaleString("ja-JP")} 円</span>` : ""}</div>`,
    ).join("");
}

async function customerPage(c, main, id, kind) {
    let { customer, reports } = await c.bundle(id);
    const saved = await c.device.read(c.scope, "customer:" + id);
    if (saved) customer = { ...customer, ...saved };
    const finance = customer.owned && navigator.onLine,
        manage = customer.role === "manager",
        editable = customer.role !== "viewer";
    const kinds = Object.keys(c.names).filter((key) => finance || !["invoice", "receipt"].includes(key));
    if (kind && !kinds.includes(kind)) throw new Error("この書類一覧は利用できません。");
    const registeredIds = new Set(reports.map((report) => report.id));
    const drafts = (await c.device.entries(c.scope))
        .filter((x) => x.key.startsWith("draft:") && x.value.customer_id === id)
        .map((x) => x.value);
    reports = [
        ...drafts,
        ...reports.filter((r) => !drafts.some((d) => r.id === d.id)),
    ].sort((a, b) => (b.date ?? "").localeCompare(a.date ?? "") ||
        (b.savedAt || b.updated_at || "").localeCompare(a.savedAt || a.updated_at || ""));

    if (kind) {
        const rows = reports.filter((report) => report.kind === kind);
        main.innerHTML = `<a href="#/customer/${c.e(id)}">‹ 顧客情報</a><div class="heading"><div><div class="eyeline">${c.e(customer.name)}</div><h1>${c.e(c.names[kind])}一覧</h1></div></div><section class="panel">${customerDocumentRows(c, id, kind, rows, registeredIds)}</section>`;
        return;
    }

    const previewLimit = 3;
    main.innerHTML = `<a href="#/customers">‹ 顧客一覧</a><div class="heading"><div><div class="eyeline">顧客情報</div><h1>${c.e(customer.name)}</h1><span class="muted">${c.e(customer.location)}</span></div><div class="actions">${manage ? `<a class="btn" href="#/edit/${id}">顧客設定</a>` : ""}${manage && !customer.localOnly ? `<a class="btn" href="#/share/${id}">担当・共有・引継ぎ</a>` : ""}</div></div>
    ${customer.localOnly ? "<p>端末に一時保存中の顧客です。</p>" : ""}${customer.role === "viewer" ? '<p class="tag">閲覧専用</p>' : ""}
    ${kinds.map((key) => {
        const rows = reports.filter((report) => report.kind === key);
        const label = c.e(c.names[key]);
        const more = rows.length > previewLimit
            ? `<div class="customer-document-more"><a class="btn" href="#/customer/${c.e(id)}/${key}" aria-label="${label}をすべて見る（${rows.length}件）">すべて見る（${rows.length}件）</a></div>`
            : "";
        return `<section class="panel" aria-labelledby="customer-${key}"><div class="row"><h2 id="customer-${key}">${label}</h2>${editable ? `<button data-add="${key}">＋ 新規作成</button>` : ""}</div>${customerDocumentRows(c, id, key, rows.slice(0, previewLimit), registeredIds)}${more}</section>`;
    }).join("")}
    ${customer.owned && c.user.admin && !customer.localOnly ? '<button class="danger" id="archive">顧客をアーカイブへ移動</button>' : ""}`;
    main.querySelectorAll("[data-add]").forEach(
        (b) =>
            (b.onclick = () =>
                c.go(
                    "report/" +
                        id +
                        "/" +
                        newId() +
                        "/" +
                        b.dataset.add +
                        "/new",
                )),
    );
    if (main.querySelector("#archive"))
        main.querySelector("#archive").onclick = async () => {
            if (
                await c.ask(
                    "アーカイブへ移動",
                    `<p>${c.e(customer.name)} と関連する報告書・請求書・領収書をアーカイブし、社外共有を解除します。</p>`,
                    "アーカイブへ移動",
                )
            ) {
                await c.api("archive/customer/" + id, "POST", {
                    action: "archive",
                });
                await c.refresh();
                c.go("customers");
            }
        };
}
function sections(c, kind, cfg) {
    const result = { common: c.catalog.common };
    if (["invoice", "receipt"].includes(kind))
        return { ...result, finance: c.catalog.finance };
    if (kind === "monthly")
        for (const k of [
            "visit",
            "current",
            "confirmed",
            "panel",
            "inspection",
        ])
            result[k] = c.catalog[k];
    for (const item of cfg.equipment || []) {
        if (kind === "monthly" && item.type !== "transformer") continue;
        result["eq_" + item.id] = {
            ...c.catalog[kind === "monthly" ? "transformer" : "machine"],
            fields:
                kind === "annual" && item.properties?.length
                    ? item.properties.map((p) => ({
                          key: "p_" + p.id,
                          label: p.name,
                          type: p.type,
                      }))
                    : c.catalog[kind === "monthly" ? "transformer" : "machine"]
                          .fields,
            title: [item.name, item.model, item.serial]
                .filter(Boolean)
                .join("　"),
        };
    }
    if (kind === "annual")
        for (const k of cfg.annual_tests || []) {
            const points = (cfg.test_points || []).filter((p) => p.kind === k);
            if (!points.length) result[k] = c.catalog[k];
            for (const p of points)
                result["pt_" + p.id] = {
                    ...c.catalog[k],
                    title: [c.catalog[k].title, p.name, p.setting, p.criterion]
                        .filter(Boolean)
                        .join("　"),
                };
        }
    return { ...result, notes: c.catalog.notes };
}
function reportDifferences(registered, current) {
    const fields = (record) => ({
        date: record.date,
        complete: record.complete ? "完了" : "未完了",
        ...record.fields,
    });
    const before = fields(registered);
    const after = fields(current);
    const textValue = (value) => String(value ?? "").replace(/\r\n?/g, "\n");
    const differences = [];
    for (const key of new Set([...Object.keys(before), ...Object.keys(after)])) {
        const oldValue = textValue(before[key]);
        const newValue = textValue(after[key]);
        if (oldValue !== newValue) differences.push({ key, oldValue, newValue });
    }
    return differences;
}

async function reportPage(c, main, customerId, id, kind, mode, { peek = false, onSaved, registeredBundle } = {}) {
    const formScope = c.scope;
    const b = registeredBundle ?? (peek ? await c.api("customers/" + customerId) : await c.bundle(customerId));
    const customer = b.customer;
    const original = b.reports.find((r) => r.id === id);
    const finance = ["invoice", "receipt"].includes(kind);
    if (!Object.hasOwn(c.names, kind) || (original && original.kind !== kind) || (peek && (!original || finance)))
        throw new Error("書類が見つかりません。");
    const receiptLineLimit = kind === "receipt" ? 12 : null;
    const isNew = !peek && mode === "new";
    if (finance && (!customer.owned || !navigator.onLine))
        throw new Error("自社の帳票はオンラインで開いてください。");
    const draft = await c.device.read(c.scope, "draft:" + id);
    if (!original && draft?.version > 0)
        throw new Error(
            "この報告書は利用できません。顧客一覧から確認してください。",
        );
    if (draft && (draft.kind !== kind || draft.customer_id !== customerId))
        throw new Error("書類が一致しません。");
    const canEdit = customer.role !== "viewer" && !original?.copied;
    const writable = canEdit && (finance || isNew || mode === "edit");
    const readOnly = !finance && !writable;
    let savedDraft = canEdit ? draft : null;
    let rec = (writable && savedDraft) || original || savedDraft;
    if (!rec && (!writable || !isNew))
        throw new Error("書類が見つかりません。");
    rec = structuredClone(
        rec || {
            id,
            kind,
            customer_id: customerId,
            date: c.today(),
            version: 0,
            complete: false,
            fields: finance
                ? {
                      finance_addressee: customer.name,
                      finance_issuer:
                          c.user.profile?.business || c.user.company,
                      ...Object.fromEntries(
                          Object.entries(customer.settings.billing || {}).map(
                              ([k, v]) => ["finance_" + k, v],
                          ),
                      ),
                      lines: [{ name: "", quantity: 1, price: "" }],
                  }
                : {},
        },
    );
    rec.savedAt ||= (await c.device.read(c.scope, "saved:" + id))?.at;
    const cfg = rec.snapshot?.settings || customer.settings;
    const groups = sections(c, kind, cfg);
    const labels = {
        date: "点検日",
        complete: "報告書の完了状態",
        lines: "明細",
    };
    const previous = () =>
        b.reports
            .filter(
                (r) => r.kind === "monthly" && r.id !== id && r.date < rec.date,
            )
            .sort((a, b) => b.date.localeCompare(a.date))[0];
    let changed = false,
        timer,
        draftWrite,
        submitting = false;
    const reportPath = `report/${customerId}/${id}/${kind}`;
    const pendingDraft = savedDraft && (!original || reportDifferences(original, savedDraft).length > 0);
    const editLabel = pendingDraft ? "下書きを編集" : "編集";
    const editLink = peek
        ? `<button type="button" class="primary" data-report-edit>${editLabel}</button>`
        : `<a class="btn primary" data-report-edit href="#/${reportPath}/edit">${editLabel}</a>`;
    const viewLink = peek
        ? '<button type="button" data-report-view>閲覧に戻る</button>'
        : `<a class="btn" href="#/${reportPath}">閲覧に戻る</a>`;
    const modeLabel = readOnly
        ? (original ? (canEdit ? "閲覧モード" : "閲覧専用") : "未登録の下書き")
        : "編集中";
    const modeControls = finance ? "" : `<div class="actions"><span class="tag">${modeLabel}</span>${
        readOnly && canEdit ? editLink : writable && !isNew ? viewLink : ""
    }</div>`;
    const dateAndStatus = readOnly
        ? '<div class="actions report-view-actions"><span id="complete" class="tag"></span><span id="pdf"></span></div>'
        : `<section class="panel">${c.field("日付", "date", rec.date, "date", "required")}<div class="actions">
            <span id="complete" class="tag"></span>${writable && !finance ? '<button id="toggle" type="button"></button>' : ""}${!writable ? '<span class="tag">閲覧専用</span>' : ""}
            </div></section>`;
    const actions = readOnly ? "" : `<div class="actions">${writable ? `<button type="button" id="stash">この端末に下書き保存</button><button class="primary" type="submit">登録・更新</button>` : ""}<span id="pdf"></span></div>`;
    const bodyTag = readOnly ? "div" : "form";
    main.innerHTML = `${peek ? "" : `<a href="#/customer/${customerId}">‹ 顧客情報</a>`}<header class="pin">
        <div class="row"><div><div class="eyeline">${c.e(customer.name)}　<span id="pin-date">${c.e(rec.date)}</span></div><h1>${c.names[kind]}</h1></div>${modeControls}</div>
        <small id="states"></small></header>
        <${bodyTag} class="report-body">${dateAndStatus}<div id="groups"></div>
        ${finance ? `<section class="panel"><h2>明細</h2><div id="lines"></div><button type="button" id="line-add">明細を追加</button>
            ${receiptLineLimit && writable ? '<p id="receipt-line-count" role="status"></p>' : ""}
            </section><div id="total" class="bottom"></div>` : ""}
        ${finance && writable ? '<p class="finance-save-status" role="status"></p>' : ""}
        ${actions}</${bodyTag}>${!peek && original && customer.owned && c.user.admin && (finance || writable || original.copied) ? '<p><button id="archive-doc" class="danger">書類をアーカイブへ移動</button></p>' : ""}`;
    const f = main.querySelector(".report-body");
    const fields = rec.fields;
    const financeStatus = f.querySelector(".finance-save-status");
    const addLine = f.querySelector("#line-add");
    const receiptLineCount = f.querySelector("#receipt-line-count");
    let retryFinanceData = null;
    function updateFinanceStatus() {
        if (!financeStatus) return;
        let text = "";
        if (retryFinanceData) {
            text = "登録結果を確認できませんでした。この画面を閉じず、接続を確認して「登録・更新」をもう一度押してください。";
        } else if (!c.online) {
            text = changed || rec.dirty || !rec.version
                ? "オフラインのため未登録です。端末に保存した下書きはオンラインに戻ってから編集・登録できます。"
                : "オフラインです。「登録・更新」には通信が必要です。";
        } else if (changed || rec.dirty) {
            text = "変更はまだ登録されていません。「登録・更新」を押してください。";
        }
        if (financeStatus.textContent !== text) financeStatus.textContent = text;
    }
    if (financeStatus) main.addEventListener("connectionchange", updateFinanceStatus);
    const groupView = (k, g) => {
        const compare = ["current", "confirmed"].includes(k);
        const fieldsHtml = g.fields
            .map((meta) => {
                const key = k + "_" + meta.key;
                labels[key] = [g.title, meta.label + (meta.unit ? "（" + meta.unit + "）" : "")].filter(Boolean).join(" ");
                const v = fields[key] ?? "";
                const label = c.e(
                    meta.label + (meta.unit ? "（" + meta.unit + "）" : ""),
                );
                if (readOnly) {
                    const display = v === "" ? '<span class="muted">—</span>' : c.e(v);
                    return `<div><dt>${label}</dt><dd>${display}</dd>${compare ? `<dd class="compare" data-prev="${key}"></dd>` : ""}</div>`;
                }
                let input;
                if (meta.type === "choice") {
                    input = `<fieldset><legend>${label}</legend><div class="choices">${["━", "○", "△", "×"].map((mark) => `<label><input type="radio" name="${key}" value="${mark}" ${checked(v === mark)}>${mark}</label>`).join("")}</div></fieldset>`;
                } else if (meta.type === "optional") {
                    input = `<label>${label}<textarea name="${key}" rows="2">${c.e(v)}</textarea></label>`;
                } else
                    input = c.field(
                        meta.label + (meta.unit ? "（" + meta.unit + "）" : ""),
                        key,
                        v,
                        meta.type,
                        meta.type === "number" ? 'step="any"' : "",
                    );
                if (compare)
                    input = `<div class="form-row">${input}<p class="compare" data-prev="${key}"></p></div>`;
                return input;
            })
            .join("");
        const rows = readOnly ? `<dl class="grid report-readings">${fieldsHtml}</dl>` : fieldsHtml;
        if (kind === "annual" && !["common", "notes"].includes(k))
            return `<details class="box" data-group="${k}"><summary>${c.e(g.title)} <span data-done></span></summary>${rows}</details>`;
        const help =
            k === "current"
                ? "点検時に読み取った指示値です。"
                : k === "confirmed"
                  ? "検針の確定時点の指示値です。"
                  : "";
        return `<section class="panel"><h2>${c.e(g.title)}</h2>${help ? `<p class="muted">${help}</p>` : ""}${rows}</section>`;
    };
    const groupsEl = f.querySelector("#groups");
    if (kind === "annual") {
        groupsEl.innerHTML =
            groupView("common", groups.common) +
            [
                [
                    "機器点検",
                    Object.keys(groups).filter((k) => k.startsWith("eq_")),
                ],
                [
                    "測定・試験",
                    Object.keys(groups).filter(
                        (k) =>
                            !["common", "notes"].includes(k) &&
                            !k.startsWith("eq_"),
                    ),
                ],
            ]
                .filter(([, ks]) => ks.length)
                .map(
                    ([title, keys]) =>
                        `<section data-parent><h2>${title} <span data-parent-done></span></h2>${keys.map((k) => groupView(k, groups[k])).join("")}</section>`,
                )
                .join("") +
            groupView("notes", groups.notes);
    } else
        groupsEl.innerHTML = Object.entries(groups)
            .map(([k, g]) => groupView(k, g))
            .join("");
    function markChange() {
        changed = true;
        retryFinanceData = null;
        clearTimeout(timer);
        timer = setTimeout(() => checkpoint(false), 450);
        hints();
    }
    function lineRow(l = {}) {
        return `<div class="line">${c.field("品名", "lineName", l.name, "text", "required")}${c.field("数量", "quantity", l.quantity ?? 1, "number", 'step="any" required')}${c.field("単価（円）", "price", l.price, "number", 'step="any" required')}<span class="amount"></span>${writable ? '<button type="button" data-remove>削除</button>' : ""}</div>`;
    }
    if (finance) {
        const lines = f.querySelector("#lines");
        lines.innerHTML = (fields.lines || []).map(lineRow).join("");
        addLine.hidden = !writable;
        addLine.onclick = () => {
            if (!writable || addLine.disabled) return;
            lines.insertAdjacentHTML("beforeend", lineRow());
            markChange();
        };
        lines.onclick = (ev) => {
            if (ev.target.matches("[data-remove]")) {
                ev.target.closest(".line").remove();
                markChange();
            }
        };
    }
    const values = () => {
        const data = new FormData(f);
        const fieldValues = {};
        for (const [k, g] of Object.entries(groups))
            for (const m of g.fields) {
                const key = k + "_" + m.key;
                fieldValues[key] = data.get(key) ?? null;
            }
        if (finance)
            fieldValues.lines = [...f.querySelectorAll(".line")].map((row) => ({
                name: row.querySelector("[name=lineName]").value,
                quantity: row.querySelector("[name=quantity]").value,
                price: row.querySelector("[name=price]").value,
            }));
        return fieldValues;
    };
    const hints = () => {
        if (writable) rec.date = f.elements.date.value;
        main.querySelector("#pin-date").textContent = rec.date;
        const status = main.querySelector("#complete");
        status.textContent = rec.complete ? "完了" : "未完了";
        status.classList.toggle("done", rec.complete);
        if (f.querySelector("#toggle"))
            f.querySelector("#toggle").textContent = rec.complete
                ? "未完了に戻す"
                : "完了にする";
        const savedAt = savedDraft?.savedAt || rec.savedAt;
        const localState = savedAt ? c.displayTime(savedAt) : "未保存";
        const registeredAt = original?.updated_at;
        const onlineState = registeredAt
            ? c.displayTime(registeredAt)
            : "未登録";
        const vals = writable ? values() : rec.fields;
        const pendingChanges = readOnly ? pendingDraft : (changed || rec.dirty) && (
            finance || !original || reportDifferences(original, { date: rec.date, complete: rec.complete, fields: vals }).length > 0
        );
        main.querySelector("#states").innerHTML =
            `<span><strong>端末の下書き</strong> ${c.e(localState)}${changed ? "（変更あり）" : ""}</span>` +
            `<span><strong>オンライン登録</strong> ${c.e(onlineState)}${pendingChanges ? "（未登録の変更あり）" : ""}</span>`;
        for (const box of main.querySelectorAll("[data-group]")) {
            const k = box.dataset.group;
            const done = groups[k].fields
                .filter((m) => m.type !== "optional")
                .every((m) => {
                    const v = vals[k + "_" + m.key];
                    return v !== null && v !== undefined && v !== "";
                });
            box.querySelector("[data-done]").textContent = done
                ? "✓ 入力完了"
                : "";
        }
        for (const parent of main.querySelectorAll("[data-parent]"))
            parent.querySelector("[data-parent-done]").textContent = [
                ...parent.querySelectorAll("[data-done]"),
            ].every((el) => el.textContent)
                ? "✓ 入力完了"
                : "";
        if (kind === "monthly") {
            const prev = previous();
            for (const el of main.querySelectorAll("[data-prev]")) {
                const k = el.dataset.prev,
                    old = prev?.fields[k],
                    v = vals[k];
                const usage =
                    k.startsWith((cfg.meter_method || "confirmed") + "_") &&
                    !k.endsWith("_demand") &&
                    old != null &&
                    old !== "" &&
                    v != null &&
                    v !== ""
                        ? `　使用量 ${((Number(v) - Number(old)) * Number(cfg.multiplier ?? 1)).toFixed(2)}`
                        : "";
                el.textContent =
                    old != null && old !== ""
                        ? `前回 ${prev.date}　${old}${usage}`
                        : "前回値なし";
            }
        }
        if (finance) {
            updateFinanceStatus();
            if (receiptLineCount) {
                const count = vals.lines.length;
                const atLimit = count >= receiptLineLimit;
                const message = `明細 ${count} / ${receiptLineLimit}件${atLimit ? "（上限に達しました。追加するには明細を削除してください）" : ""}`;
                addLine.disabled = atLimit;
                if (receiptLineCount.textContent !== message) receiptLineCount.textContent = message;
            }
            const totals = total(kind, vals.lines || []);
            main.querySelector("#total").textContent =
                `小計 ${totals.subtotal.toLocaleString("ja-JP")} 円　税額 ${totals.tax.toLocaleString("ja-JP")} 円　合計 ${totals.total.toLocaleString("ja-JP")} 円`;
            f.querySelectorAll(".line").forEach(
                (row) =>
                    (row.querySelector(".amount").textContent =
                        amount({
                            quantity:
                                row.querySelector("[name=quantity]").value,
                            price: row.querySelector("[name=price]").value,
                        }) + " 円"),
            );
        }
    };
    const pdf = f.querySelector("#pdf");
    function drawPdfButtons() {
        pdf.innerHTML =
            rec.version && navigator.onLine
                ? (kind === "annual"
                      ? [
                            ["machines", "機器点検のPDF"],
                            ["tests", "測定・試験のPDF"],
                        ]
                      : [["main", "PDFを開く"]]
                  )
                      .map(
                          ([p, l]) => !finance && canEdit
                              ? `<button type="button" data-pdf-part="${p}">${l}</button>`
                              : `<a class="btn" href="/api/reports/${id}/pdf/${p}" target="_blank" rel="noopener">${l}</a>`,
                      )
                      .join(" ")
                : "";
    }
    main.addEventListener("connectionchange", drawPdfButtons);
    drawPdfButtons();
    async function checkpoint(explicit) {
        clearTimeout(timer);
        if (
            !main.isConnected ||
            formScope !== c.scope ||
            formScope !== c.device.activeScope() ||
            !writable
        )
            return;
        if (!changed && !explicit) return draftWrite;
        const data = values();
        const newChanges = changed;
        changed = false;
        rec = {
            ...rec,
            fields: data,
            date: f.elements.date.value,
            dirty: true,
            localCustomer: !!customer.localOnly,
            token: !finance || newChanges ? newId() : rec.token || newId(),
            savedAt: finance || explicit ? new Date().toISOString() : rec.savedAt,
        };
        const written = { ...rec };
        const write = c.device.put(c.scope, "draft:" + id, written);
        draftWrite = write;
        try {
            if (await write === false) {
                changed = true;
                if (main.isConnected) hints();
                return false;
            }
            savedDraft = written;
            if (explicit)
                await c.device.put(c.scope, "saved:" + id, {
                    customer_id: customerId,
                    ...(finance ? { kind } : {}),
                    at: rec.savedAt,
                });
            if (main.isConnected) hints();
            return true;
        } finally {
            if (draftWrite === write) draftWrite = null;
        }
    }
    if (writable) {
        c.setPersist(() => checkpoint(false));
        f.addEventListener("focusout", () => {
            if (changed) checkpoint(false);
        });
    }
    if (writable) f.oninput = (ev) => {
        const input = ev.target;
        if (input.type === "number") {
            let hint = input.nextElementSibling;
            if (!hint?.classList.contains("number-hint")) {
                hint = document.createElement("small");
                hint.className = "number-hint";
                input.after(hint);
            }
            const invalid =
                input.validity.badInput || input.validity.stepMismatch;
            input.setAttribute("aria-invalid", String(invalid));
            hint.textContent = invalid
                ? "半角の数字と小数点で入力してください。"
                : "";
        }
        markChange();
    };
    if (f.querySelector("#stash"))
        f.querySelector("#stash").onclick = async () => {
            if (await checkpoint(true)) c.notice("この端末に下書き保存しました。");
        };
    if (f.querySelector("#toggle"))
        f.querySelector("#toggle").onclick = () => {
            rec.complete = !rec.complete;
            markChange();
        };
    if (!writable && finance) {
        f.querySelectorAll("input,select,textarea").forEach(
            (el) => (el.disabled = true),
        );
    }
    async function registerReport(forPdf = false) {
        if (submitting || !writable) return;
        if (!navigator.onLine) {
            if (!await checkpoint(true)) return;
            if (finance) updateFinanceStatus();
            c.message(
                "この端末に保存しました。オンラインで「登録・更新」を押してください。",
            );
            return;
        }
        submitting = true;
        f.inert = true;
        try {
            await checkpoint(false);
            if (customer.localOnly) {
                const created = await saveCustomer(c, customer);
                if (!created) return;
                customer.localOnly = false;
                rec.localCustomer = false;
            }
            let data = retryFinanceData ?? {
                kind,
                date: f.elements.date.value,
                complete: rec.complete,
                fields: values(),
                version: rec.version || 0,
                token: rec.token || newId(),
            };
            rec = { ...rec, ...data, dirty: true };
            if (await c.device.put(c.scope, "draft:" + id, rec) === false) return;
            for (;;) {
                let result;
                try {
                    result = await c.api(
                        "customers/" + customerId + "/reports/" + id,
                        "PUT",
                        data,
                    );
                } catch (err) {
                    if (finance && (err instanceof TypeError || err.status >= 500)) {
                        retryFinanceData = data;
                        return;
                    }
                    retryFinanceData = null;
                    if (err.status !== 409 || !err.current) throw err;
                    if (forPdf) throw new Error("別の更新があります。編集画面の「登録・更新」で内容を確認してください。");
                    const server = err.current;
                    const mine = {
                            ...data.fields,
                            date: data.date,
                            complete: data.complete,
                        },
                        theirs = {
                            ...server.fields,
                            date: server.date,
                            complete: server.complete,
                            editor: server.editor,
                            updated_at: server.updated_at,
                        };
                    const answer = await reconcile(
                        c,
                        mine,
                        theirs,
                        [
                            ...new Set([
                                ...Object.keys(mine),
                                ...Object.keys(server.fields),
                            ]),
                        ],
                        labels,
                    );
                    if (!answer) return;
                    const { date, complete, ...fields } = answer;
                    data = {
                        ...data,
                        date,
                        complete,
                        fields,
                        version: server.version,
                        token: newId(),
                    };
                    if (await c.device.put(c.scope, "draft:" + id, {
                        ...rec, ...data, dirty: true,
                    }) === false) return;
                    continue;
                }
                if (finance && !result?.report) {
                    retryFinanceData = data;
                    return;
                }
                if (!result?.report?.version) throw new Error("登録結果を確認できませんでした。");
                retryFinanceData = null;
                rec = { ...result.report, savedAt: rec.savedAt };
                changed = false;
                await c.device.drop(c.scope, "draft:" + id);
                if (finance) await c.device.drop(c.scope, "saved:" + id);
                if (peek) {
                    c.setPersist(null);
                    const updateCache = c.device.read(c.scope, "bundle:" + customerId).then((cached) => cached && c.bundle(customerId));
                    const [view] = await Promise.allSettled([
                        onSaved?.({ ...b, reports: b.reports.map((report) => report.id === id ? result.report : report) }),
                        updateCache,
                    ]);
                    if (view.status === "rejected") throw view.reason;
                } else {
                    if ((isNew || !finance) && main.isConnected)
                        history.replaceState(null, "", "#/" + reportPath);
                    await c.bundle(customerId);
                    c.notice("オンライン登録が完了しました。");
                    c.setPersist(null);
                    await c.render();
                }
                return result.saved_version ?? result.report.version;
            }
        } finally {
            submitting = false;
            f.inert = false;
            updateFinanceStatus();
        }
    }
    if (writable) f.onsubmit = (ev) => {
        ev.preventDefault();
        return registerReport();
    };
    async function openPdf(path, version, registerFirst = false) {
        if (!navigator.onLine) {
            c.message("PDFはオンラインで開いてください。");
            return;
        }
        if (registerFirst && !f.reportValidity()) return;
        const tab = window.open("about:blank", "_blank");
        if (!tab) {
            c.message(
                "PDFを開くにはこのサイトの別タブ表示を許可してください。",
            );
            return;
        }
        tab.opener = null;
        try {
            if (registerFirst) {
                version = await registerReport(true);
                if (!version || tab.closed) {
                    tab.close();
                    return;
                }
            }
            tab.location = await c.binary(version ? path + "?version=" + version : path);
        } catch (err) {
            tab.close();
            throw err;
        }
    }
    pdf.onclick = (ev) => {
        const trigger = ev.target.closest("a,button[data-pdf-part]");
        if (!trigger) return;
        ev.preventDefault();
        if (!trigger.dataset.pdfPart) return openPdf(new URL(trigger.href).pathname.slice(5));
        const path = "reports/" + id + "/pdf/" + trigger.dataset.pdfPart;
        if (!original || !navigator.onLine) return openPdf(path, original?.version);
        const current = readOnly
            ? savedDraft || original
            : { date: f.elements.date.value, complete: rec.complete, fields: values() };
        const differences = reportDifferences(original, current);
        if (!differences.length) return openPdf(path, original.version);

        const dialog = main.ownerDocument.createElement("dialog");
        let status = "入力中の変更が、まだオンライン登録されていません。";
        if (savedDraft) {
            status = reportDifferences(savedDraft, current).length
                ? "一時保存したあとに、さらに入力した変更があります。"
                : "この端末に一時保存した内容が、まだオンライン登録されていません。";
        }
        const rows = differences.map(({ key, oldValue, newValue }) =>
            `<tr><th scope="row">${c.e(labels[key] || key)}</th><td>${c.e(oldValue || "（空欄）")}</td><td>${c.e(newValue || "（空欄）")}</td></tr>`,
        ).join("");
        setDialogContent(dialog, "未登録の変更があります", `<p>${status}</p>
            <details class="pdf-differences"><summary>変更内容を確認（${differences.length}件）</summary>
            <table><thead><tr><th scope="col">項目</th><th scope="col">登録済み</th><th scope="col">今回の入力</th></tr></thead><tbody>${rows}</tbody></table></details>
            <div class="actions"><button type="button" data-action="back">${readOnly ? "閉じる" : "編集に戻る"}</button><button type="button" data-action="registered">登録済みの内容でPDFを開く</button>${readOnly ? editLink : '<button type="button" class="primary" data-action="register">変更を登録してPDFを開く</button>'}</div>`);
        dialog.onclose = () => dialog.remove();
        dialog.onclick = (event) => {
            if (event.target.closest("[data-report-edit]")) {
                dialog.close();
                return;
            }
            const action = event.target.closest("button[data-action]")?.dataset.action;
            if (!action) return;
            dialog.close();
            if (action !== "back") return openPdf(path, original.version, action === "register");
        };
        main.append(dialog);
        dialog.showModal();
    };
    const archive = main.querySelector("#archive-doc");
    if (archive)
        archive.onclick = async () => {
            if (
                await c.ask(
                    "アーカイブへ移動",
                    `<p>${c.e(customer.name)}　${c.e(rec.date)} の${c.names[kind]}を通常の一覧と出力から外します。</p>`,
                    "アーカイブへ移動",
                )
            ) {
                await c.api("archive/report/" + id, "POST", {
                    action: "archive",
                });
                await c.device.drop(c.scope, "draft:" + id);
                c.setPersist(null);
                c.go("customer/" + customerId);
            }
        };
    hints();
}
export { customerForm, customerPage, reportPage };
