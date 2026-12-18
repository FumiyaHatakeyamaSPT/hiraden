const scale = 1000000n;
function scaled(value) {
    const raw = String(value ?? "").trim();
    const match = /^(-?)(\d+)(?:\.(\d{0,6}))?$/.exec(raw);
    if (!match) return 0n;
    const n =
        BigInt(match[2]) * scale + BigInt((match[3] || "").padEnd(6, "0"));
    return match[1] ? -n : n;
}
function rounded(n, d) {
    const sign = n < 0n ? -1n : 1n;
    const abs = n * sign;
    return sign * ((2n * abs + d) / (2n * d));
}
function ceiling(n, d) {
    return n / d + (n % d > 0n ? 1n : 0n);
}
function display(n, denominator) {
    const milli = rounded(n * 1000n, denominator);
    const abs = milli < 0n ? -milli : milli;
    const digits = String(abs % 1000n)
        .padStart(3, "0")
        .replace(/0+$/, "");
    return (
        (milli < 0n ? "-" : "") +
        (abs / 1000n).toLocaleString("ja-JP") +
        (digits ? "." + digits : "")
    );
}
const product = (line) => scaled(line.quantity) * scaled(line.price);
function amount(line) {
    return display(product(line), scale * scale);
}
function total(kind, lines) {
    const unit = scale * scale;
    const sum = lines.reduce((n, l) => n + product(l), 0n);
    if (kind === "receipt") {
        const tax = ceiling(sum, 10n * unit);
        return {
            subtotal: display(sum, unit),
            tax: display(tax, 1n),
            total: display(ceiling(sum + tax * unit, unit), 1n),
        };
    }
    return {
        subtotal: display(sum * 10n, 11n * unit),
        tax: display(sum, 11n * unit),
        total: display(sum, unit),
    };
}
export { amount, total };
