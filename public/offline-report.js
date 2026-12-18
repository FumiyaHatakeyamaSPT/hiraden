function pick(source, keys) {
    return Object.fromEntries(keys.filter((key) => Object.hasOwn(source, key)).map((key) => [key, source[key]]));
}

// Offline editing uses the historical form definition. PDFs are generated on the server.
function forOfflineEditor(report) {
    if (!report.snapshot) return report;
    const original = report.snapshot.settings ?? {};
    const settings = {};
    const equipment = Object.values(original.equipment ?? {});
    const labels = ["id", "name", "model", "serial"];
    if (report.kind === "monthly") {
        Object.assign(settings, pick(original, ["meter_method", "multiplier"]));
        settings.equipment = equipment.filter((item) => item.type === "transformer")
            .map((item) => pick(item, [...labels, "type"]));
    } else if (report.kind === "annual") {
        settings.equipment = equipment.map((item) => ({
            ...pick(item, labels),
            properties: Object.values(item.properties ?? {}).map((property) => pick(property, ["id", "name", "type"])),
        }));
        settings.annual_tests = Object.values(original.annual_tests ?? {});
        settings.test_points = Object.values(original.test_points ?? {})
            .filter((point) => settings.annual_tests.includes(point.kind))
            .map((point) => pick(point, ["id", "kind", "name", "criterion", "setting"]));
    }
    return { ...report, snapshot: { settings } };
}

export function offlineEntry(key, value) {
    if (key.startsWith("draft:")) {
        if (["invoice", "receipt"].includes(value.kind)) {
            return pick(value, ["id", "customer_id", "kind", "date", "fields", "complete", "version", "dirty", "token", "savedAt"]);
        }
        return forOfflineEditor(value);
    }
    if (key.startsWith("bundle:")) {
        return { ...value, reports: value.reports.map(forOfflineEditor) };
    }
    return value;
}
