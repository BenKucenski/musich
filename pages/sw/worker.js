/*
 * Opens the library without a connection. library.js fills the cache when the user
 * keeps songs offline; this only serves it, preferring the server when it answers.
 */
'use strict';

const SHELL = 'musich-shell';
const ASSETS = ['/library.js', '/mixer', '/visualizer', '/style.css'];

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', event => event.waitUntil(self.clients.claim()));

self.addEventListener('fetch', event => {
    const url = new URL(event.request.url);
    if (url.origin !== location.origin) return;

    if (event.request.method === 'POST' && url.pathname === '/signout') {
        // Signing out removes everything kept on this device.
        event.respondWith(fetch(event.request).then(async response => {
            for (const name of await caches.keys()) if (name.startsWith('musich-')) await caches.delete(name);
            return response;
        }));
        return;
    }
    if (event.request.method !== 'GET') return;

    const page = event.request.mode === 'navigate' && ['/', '/home', '/library'].includes(url.pathname);
    if (!page && !ASSETS.includes(url.pathname)) return;
    event.respondWith(fetch(event.request).catch(async error => {
        const cached = await caches.match(page ? '/library' : url.pathname, {cacheName: SHELL});
        if (cached) return cached;
        throw error;
    }));
});
