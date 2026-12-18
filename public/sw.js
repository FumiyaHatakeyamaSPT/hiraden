const cacheName = "inspection-shell-customer-receipt-table-v1";
const shell = [
    "/workspace.html",
    "/app.css",
    "/fonts/YakuHanJP-Regular.woff2",
    "/fonts/YakuHanJP-Bold.woff2",
    "/app.js",
    "/dialog.js",
    "/device.js",
    "/offline-report.js",
    "/money.js",
    "/editor.js",
    "/office.js",
    "/inspection-fields.json",
    "/manifest.webmanifest",
    "/icons/icon-192.png",
    "/icons/icon-512.png",
];
self.addEventListener("install", (event) => {
    event.waitUntil(
        caches
            .open(cacheName)
            .then((cache) => cache.addAll(shell))
            .then(() => self.skipWaiting()),
    );
});
self.addEventListener("activate", (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) =>
                Promise.all(
                    keys
                        .filter(
                            (key) =>
                                key.startsWith("inspection-shell-") &&
                                key !== cacheName,
                        )
                        .map((key) => caches.delete(key)),
                ),
            )
            .then(() => self.clients.claim()),
    );
});
self.addEventListener("fetch", (event) => {
    const url = new URL(event.request.url);
    if (event.request.method !== "GET" || url.origin !== self.location.origin)
        return;
    if (event.request.mode === "navigate" && ["/", "/first-login", "/first-login/"].includes(url.pathname)) {
        event.respondWith(
            caches
                .open(cacheName)
                .then((cache) => cache.match("/workspace.html")),
        );
    } else if (shell.includes(url.pathname)) {
        event.respondWith(
            caches
                .open(cacheName)
                .then((cache) => cache.match(url.pathname))
                .then((hit) => hit || fetch(event.request)),
        );
    }
});
