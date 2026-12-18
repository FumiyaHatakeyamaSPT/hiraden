import { offlineEntry } from "./offline-report.js";

const pointer = "inspection.active.v1";
export const activeScope = () => localStorage.getItem(pointer);
export const activate = (scope) =>
    scope
        ? localStorage.setItem(pointer, scope)
        : localStorage.removeItem(pointer);
const dbPromise = new Promise((resolve, reject) => {
    // Older tabs must release their unrestricted writer when the new policy opens the database.
    const open = indexedDB.open("inspection-workspace", 3);
    open.onupgradeneeded = (event) => {
        if (event.oldVersion === 0) {
            const store = open.result.createObjectStore("entries", {
                keyPath: ["scope", "key"],
            });
            store.createIndex("scope", "scope");
            return;
        }
        if (event.oldVersion >= 2) return;
        const cursor = open.transaction.objectStore("entries").openCursor();
        cursor.onsuccess = () => {
            const row = cursor.result;
            if (!row) return;
            const entry = row.value;
            const value = offlineEntry(entry.key, entry.value);
            if (value !== entry.value) row.update({ ...entry, value });
            row.continue();
        };
    };
    open.onblocked = () => reject(new Error("旧版を開いているほかのタブを閉じて、この画面を再読み込みしてください。"));
    open.onsuccess = () => {
        open.result.onversionchange = () => open.result.close();
        resolve(open.result);
    };
    open.onerror = () => reject(open.error);
});
async function transaction(mode, work) {
    const db = await dbPromise;
    return new Promise((resolve, reject) => {
        const tx = db.transaction("entries", mode);
        const result = work(tx.objectStore("entries"));
        tx.oncomplete = () => resolve(result?.result);
        tx.onabort = tx.onerror = () =>
            reject(tx.error || new Error("端末の保存領域を確認してください。"));
    });
}
export const read = async (scope, key) =>
    (await transaction("readonly", (s) => s.get([scope, key])))?.value;
function customerId(key, value) {
    if (key.startsWith("bundle:")) return value.customer.id;
    if (key.startsWith("customer:")) return value.id;
    return value.customer_id;
}

const financial = (value) => ["invoice", "receipt"].includes(value.kind);

function canStore(key, role) {
    if (key.startsWith("customer:")) return role === "manager";
    if (key.startsWith("draft:")) return role && role !== "viewer";
    return Boolean(role);
}

export async function put(scope, key, value) {
    const id = customerId(key, value);
    let stored = false;
    await transaction("readwrite", (store) => {
        function save() {
            store.put({ scope, key, value: offlineEntry(key, value) });
            stored = true;
        }
        if (!id || (key.startsWith("customer:") && value.localOnly)) {
            save();
            return;
        }
        // Check permission in the same transaction as an autosave, including writes from other tabs.
        const inventory = store.get([scope, "inventory"]);
        inventory.onsuccess = () => {
            const customer = inventory.result?.value.find((item) => item.id === id);
            const role = customer?.role;
            if ((!financial(value) || customer?.owned && role !== "viewer") && (!inventory.result || canStore(key, role))) save();
            else if (!financial(value) && !role && (key.startsWith("draft:") || key.startsWith("saved:"))) {
                const parent = store.get([scope, "customer:" + id]);
                parent.onsuccess = () => {
                    if (parent.result?.value.localOnly) save();
                };
            }
        };
    });
    return stored;
}
export const drop = (scope, key) =>
    transaction("readwrite", (s) => s.delete([scope, key]));
export const entries = (scope) =>
    transaction("readonly", (s) => s.index("scope").getAll(scope));
export const clearScope = (scope) =>
    transaction("readwrite", (s) => {
        const cursor = s.index("scope").openKeyCursor(scope);
        cursor.onsuccess = () => {
            const row = cursor.result;
            if (row) {
                s.delete(row.primaryKey);
                row.continue();
            }
        };
    });

// A full list, a checked batch of sites, or the response for one customer can establish access.
export async function reconcileAccess(scope, { customers, sites = new Map(), detail, revision }) {
    const removed = new Set();
    let applied = false;
    let nextRevision;
    await transaction("readwrite", (store) => {
        const query = store.index("scope").getAll(scope);
        query.onsuccess = () => {
            const rows = query.result;
            let previous = rows.find((row) => row.key === "inventory")?.value;
            nextRevision = rows.find((row) => row.key === "accessRevision")?.value ?? 0;
            if (revision !== undefined && revision !== nextRevision) return;
            if (!previous && [...sites.values()].includes(null)) {
                // Early versions could cache a detail without ever visiting the list.
                previous = rows.filter((row) => row.key.startsWith("bundle:")).map((row) => {
                    const { settings, ...summary } = row.value.customer;
                    return summary;
                });
            }
            const previousRoles = new Map((previous ?? []).map((c) => [c.id, c.role]));
            if (detail && previous && !previousRoles.has(detail.customer.id)) return;
            const local = new Set(rows.filter((r) => r.key.startsWith("customer:") && r.value.localOnly)
                .map((r) => r.value.id));
            const next = customers ?? (previous ?? []).filter((c) => sites.get(c.id) !== null)
                .map((c) => sites.has(c.id) ? { ...c, role: sites.get(c.id).role } : c);
            const roles = new Map(next.map((c) => [c.id, c.role]));
            const ownedSites = new Set(next.filter((c) => c.owned).map((c) => c.id));
            const validReports = new Map();
            for (const [id, grant] of sites) {
                if (grant) validReports.set(id, new Set(grant.ids));
                else removed.add(id);
            }
            for (const id of previousRoles.keys()) {
                if (!roles.has(id)) removed.add(id);
            }
            const localReports = new Set(rows.filter((row) => row.key.startsWith("draft:") && !row.value.version)
                .map((row) => row.value.id));
            for (const { key, value } of rows) {
                const id = customerId(key, value);
                if (!id || (!customers && !sites.has(id))) continue;
                if (local.has(id) && !previousRoles.has(id) && !sites.has(id)) continue;
                const grant = sites.get(id);
                const role = grant?.role ?? roles.get(id);
                if (!role) {
                    removed.add(id);
                    store.delete([scope, key]);
                    continue;
                }
                const valid = financial(value)
                    ? (Array.isArray(grant?.financial_ids) ? new Set(grant.financial_ids) : undefined)
                    : validReports.get(id);
                if (financial(value) && (!ownedSites.has(id) || role === "viewer") || !canStore(key, role) ||
                    (valid && key.startsWith("draft:") && value.version > 0 && !valid.has(value.id)) ||
                    (valid && key.startsWith("saved:") && !valid.has(key.slice(6)) &&
                        (role === "viewer" || !localReports.has(key.slice(6))))) {
                    store.delete([scope, key]);
                } else if (key.startsWith("bundle:") && !detail && (grant || value.customer.role !== role)) {
                    if (grant?.customer && grant.customer.version >= value.customer.version) value.customer = grant.customer;
                    value.customer.role = role;
                    if (valid) value.reports = value.reports.filter((report) => valid.has(report.id));
                    store.put({ scope, key, value });
                }
            }
            if (detail) {
                const key = "bundle:" + detail.customer.id;
                store.put({ scope, key, value: offlineEntry(key, detail) });
            }
            // Detail can arrive before the first authoritative list has been fetched.
            if (customers || previous || removed.size) store.put({ scope, key: "inventory", value: next });
            if (removed.size || previousRoles.size !== roles.size ||
                next.some((c) => previousRoles.get(c.id) !== c.role)) {
                store.put({ scope, key: "accessRevision", value: ++nextRevision });
            }
            applied = true;
        };
    });
    return { applied, removed: [...removed], revision: nextRevision };
}
