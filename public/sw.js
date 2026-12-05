// OrbiTouch ATS — Network-First Service Worker (Always loads latest live server updates immediately)
self.addEventListener('install', () => {
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(self.clients.claim());
});

self.addEventListener('fetch', (event) => {
    if (event.request.method !== 'GET') {
        return;
    }
    event.respondWith(
        fetch(event.request).catch(() => new Response(
            '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Offline — OrbiTouch ATS</title><style>body{font-family:system-ui,sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;background:#F4F6FB;color:#1e293b;text-align:center;padding:24px}.card{background:#fff;padding:28px;border-radius:16px;box-shadow:0 4px 20px rgba(0,0,0,.08);max-width:360px}button{background:#5B21B6;color:#fff;border:0;padding:10px 20px;border-radius:10px;font-weight:700;cursor:pointer;margin-top:12px}</style></head><body><div class="card"><h2>No Internet Connection</h2><p>OrbiTouch ATS needs an active internet connection to sync live recruitment data.</p><button onclick="location.reload()">Retry</button></div></body></html>',
            { status: 503, headers: { 'Content-Type': 'text/html; charset=UTF-8' } }
        ))
    );
});
