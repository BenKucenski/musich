/*
 * The library: folder tree (left), the open folder as a track list (right) and the
 * player (bottom). Browsing never leaves the page, so the music keeps playing.
 */
'use strict';

const $ = selector => document.querySelector(selector);
const account = $('#library').dataset.account;
const tree = $('#tree');
const list = $('#list');
const menu = $('#menu');
const dialog = $('#dialog');
const searchBox = $('#search');
const subfolders = $('#include-subfolders');
const audio = $('#track-audio');
const collator = new Intl.Collator(undefined, {numeric: true, sensitivity: 'base'});

let folders, children, tracksIn, trackAt;
let playlists = new Map();   // playlist folder => its id
let places = load('places', {});   // playlist id => where it was left
let current = '';            // open folder, '' is the top
let selected = new Set();    // paths of tracks and folders
let anchor = null;
let search = '';

// The queue is separate from what's on screen, so browsing doesn't change what plays.
// source is the folder being played, or null for search results and hand-picked songs.
const queue = {items: [], position: -1, source: null, deep: false};

// ---- storage ---------------------------------------------------------
function load(key, fallback) {
    try {
        return JSON.parse(localStorage.getItem(`musich:${key}:${account}`)) ?? fallback;
    } catch {
        return fallback;
    }
}

function store(key, value) {
    try {
        localStorage.setItem(`musich:${key}:${account}`, JSON.stringify(value));
    } catch {
        // Everything still works when browser storage is blocked.
    }
}

const expanded = new Set(load('expanded', []));
const listOpen = new Set(load('list-open', []));   // folders expanded in the list
subfolders.checked = load('subfolders', true) === true;
let shuffle = load('shuffle', false) === true;
let loop = load('loop', true) === true;
if (load('drag', 'copy') === 'move') $('input[name="drag-mode"][value="move"]').checked = true;

// ---- library data ----------------------------------------------------
const parentOf = path => path.slice(0, Math.max(0, path.lastIndexOf('/')));
const nameOf = path => path.slice(path.lastIndexOf('/') + 1);
const join = (folder, name) => folder === '' ? name : `${folder}/${name}`;
const label = folder => folder === '' ? 'Music' : nameOf(folder);
const isFolder = path => folders.has(path);
const isPlaylist = folder => playlists.has(folder);
/** A playlist always plays the songs in its subfolders too. */
const deepFor = folder => isPlaylist(folder) || subfolders.checked;
const folderIcon = folder => isPlaylist(folder) ? '🎶' : '📁';
const within = (path, folder) => folder === '' || path === folder || path.startsWith(folder + '/');

/** The two default folders stay at the top; everything else is by name. */
const rank = folder => ({'By Artist and Album': 0, 'Imported': 1})[folder] ?? 2;

function index(library) {
    playlists = new Map(Object.entries(library.playlists ?? {}));
    for (const [id, place] of Object.entries(library.places ?? {})) {
        if (!places[id] || (place?.savedAt ?? 0) > (places[id].savedAt ?? 0)) places[id] = place;
    }
    folders = new Set(library.folders);
    children = new Map(library.folders.map(folder => [folder, []]));
    tracksIn = new Map(library.folders.map(folder => [folder, []]));
    trackAt = new Map();
    for (const folder of library.folders) if (folder !== '') children.get(parentOf(folder)).push(folder);
    for (const kids of children.values()) kids.sort((a, b) => rank(a) - rank(b) || collator.compare(nameOf(a), nameOf(b)));
    for (const track of library.tracks) {
        tracksIn.get(parentOf(track.path)).push(track);
        trackAt.set(track.path, track);
    }
}

/** The tracks a folder plays, in list order: each subfolder's when included, then its own. */
function tracksUnder(folder, deep) {
    const own = tracksIn.get(folder) ?? [];
    return deep ? (children.get(folder) ?? []).flatMap(child => tracksUnder(child, true)).concat(own) : [...own];
}

/** Everything below a folder that has folders or songs to show. */
const foldersUnder = folder => children.get(folder).flatMap(child => [child, ...foldersUnder(child)]);

/** The open folder's rows, including what's inside any expanded folder. */
const rowsUnder = folder => [
    ...children.get(folder).flatMap(child => listOpen.has(child) ? [child, ...rowsUnder(child)] : [child]),
    ...tracksIn.get(folder).map(track => track.path)
];

/** A selected folder already covers anything selected inside it. */
const topmost = items => items.filter(item => !items.some(other => other !== item && isFolder(other) && within(item, other)));

function setOpen(paths, open) {
    for (const path of paths) {
        if (open) {
            listOpen.add(path);
        } else {
            listOpen.delete(path);
            for (const picked of [...selected]) if (picked !== path && within(picked, path)) selected.delete(picked);
        }
    }
    store('list-open', [...listOpen]);
    renderList();
}

// ---- offline copies --------------------------------------------------
// Audio is kept in the browser's cache storage, which only exists over HTTPS or on localhost.
const offlineReady = 'caches' in window && 'serviceWorker' in navigator;
const keepDays = Number($('#library').dataset.keepDays);
const KEEP_MS = keepDays * 86400 * 1000;
const audioCache = `musich-audio-${account}`;
const saved = new Set();     // hashes kept on this device
const audioUrl = hash => '/audio?track=' + encodeURIComponent(hash);
const keepPlayed = offlineReady && $('#library').dataset.keepPlayed === '1';
let downloading = null;        // set while a folder is downloading

async function cachedAudio(hash) {
    if (!offlineReady) return null;
    try {
        const response = await (await caches.open(audioCache)).match(audioUrl(hash));
        if (response && Date.now() - Number(response.headers.get('X-Saved-At')) < KEEP_MS) return await response.blob();
    } catch {
        // Unreadable storage just means downloading again.
    }
    return null;
}

async function keepAudio(hash, blob) {
    const cache = await caches.open(audioCache);
    await cache.put(audioUrl(hash), new Response(blob, {headers: {'Content-Type': 'audio/mpeg', 'X-Saved-At': String(Date.now())}}));
    saved.add(hash);
    showSaved();
}

async function downloadAudio(hash, signal) {
    const response = await fetch(audioUrl(hash), {signal});
    if (!response.ok || !response.headers.get('Content-Type')?.startsWith('audio/mpeg')) throw new Error('download');
    return response.blob();
}

/** Keeps a copy of the page itself, so the library opens without a connection. */
async function keepShell() {
    if (!offlineReady || (!keepPlayed && !saved.size)) return;
    try {
        await navigator.serviceWorker.register('/sw');
        const cache = await caches.open('musich-shell');
        for (const url of ['/library', '/library.js', '/mixer', '/visualizer', '/style.css']) {
            const response = await fetch(url, {cache: 'reload'});
            if (response.ok && !response.redirected) await cache.put(url, response);
        }
    } catch {
        // Offline now: the copy from last time stays.
    }
}

/** Drops copies older than the chosen number of days and notes what is left. */
async function loadSaved() {
    if (!offlineReady) return;
    const cache = await caches.open(audioCache);
    for (const request of await cache.keys()) {
        const response = await cache.match(request);
        if (Date.now() - Number(response.headers.get('X-Saved-At')) < KEEP_MS) saved.add(new URL(request.url).searchParams.get('track'));
        else await cache.delete(request);
    }
    showSaved();
}

function showSaved() {
    const clear = $('#clear-offline');
    clear.hidden = saved.size === 0;
    clear.textContent = `Remove ${saved.size} saved`;
    for (const row of list.querySelectorAll('.row')) {
        row.querySelector('.saved-mark').hidden = !saved.has(trackAt.get(row.dataset.path)?.hash);
    }
}

/** Downloads what is selected, or else the open folder; saving again restarts their time. */
async function saveOffline() {
    if (downloading) {
        downloading.abort();
        return;
    }
    const here = () => [...(subfolders.checked ? children.get(current) : []), ...tracksIn.get(current).map(track => track.path)];
    const picked = selected.size ? topmost([...selected]) : search ? visible() : here();
    const tracks = picked.flatMap(path => isFolder(path) ? tracksUnder(path, subfolders.checked) : [trackAt.get(path)]);
    const hashes = [...new Set(tracks.map(track => track.hash))];
    if (!hashes.length) {
        toast('There are no songs here to save.', true);
        return;
    }
    const controller = downloading = new AbortController();
    const control = $('#save-offline');
    let done = 0;
    try {
        void navigator.storage?.persist?.();
        for (const hash of hashes) {
            control.textContent = `Cancel (${done} of ${hashes.length})`;
            const blob = await cachedAudio(hash) ?? await downloadAudio(hash, controller.signal);
            controller.signal.throwIfAborted();
            await keepAudio(hash, blob);
            done++;
        }
        toast(`${done} song${done === 1 ? '' : 's'} saved on this device for ${keepDays} day${keepDays === 1 ? '' : 's'}.`);
    } catch (error) {
        const reason = error.name === 'QuotaExceededError' ? 'This device is out of space.'
            : controller.signal.aborted ? 'Stopped.' : 'A download failed.';
        toast(`${reason} Saved ${done} of ${hashes.length}.`, true);
    } finally {
        downloading = null;
        control.textContent = '⬇ Save offline';
        await keepShell();
    }
}

const countUnder = folder => tracksIn.get(folder).length + children.get(folder).reduce((n, child) => n + countUnder(child), 0);

// ---- rendering -------------------------------------------------------
function element(tag, properties = {}, ...content) {
    const node = Object.assign(document.createElement(tag), properties);
    node.append(...content);
    return node;
}

function button(text, title, action) {
    const node = element('button', {type: 'button', textContent: text, title});
    node.addEventListener('click', event => {
        event.stopPropagation();
        action(node);
    });
    node.addEventListener('dblclick', event => event.stopPropagation());
    return node;
}

function renderTree() {
    const rows = [];
    const add = (folder, depth) => {
        const kids = children.get(folder);
        const open = folder === '' || expanded.has(folder);
        const row = element('div', {className: 'tree-row' + (folder === current && !search ? ' active' : ''), tabIndex: 0},
            element('span', {className: 'tree-caret', textContent: folder !== '' && kids.length ? (open ? '▾' : '▸') : ''}),
            element('span', {textContent: queue.source === folder ? '🔊' : folderIcon(folder)}),
            element('span', {className: 'tree-name', textContent: label(folder), title: folder || 'Music'}),
            element('span', {className: 'tree-count', textContent: countUnder(folder)}));
        row.style.paddingLeft = `${0.4 + depth * 0.9}rem`;
        row.dataset.folder = folder;
        row.draggable = folder !== '';
        rows.push(row);
        if (open) kids.forEach(child => add(child, depth + 1));
    };
    add('', 0);
    tree.replaceChildren(...rows);
}

function renderPath() {
    if (search) {
        $('#path').replaceChildren(element('button', {type: 'button', textContent: `Search: ${search}`}));
        return;
    }
    const parts = current === '' ? [] : current.split('/');
    const crumbs = ['', ...parts.map((_, i) => parts.slice(0, i + 1).join('/'))];
    $('#path').replaceChildren(...crumbs.flatMap((folder, i) => {
        const crumb = button(label(folder), folder || 'Music', () => openFolder(folder));
        crumb.dataset.folder = folder;
        return i ? [element('span', {className: 'muted', textContent: '›'}), crumb] : [crumb];
    }));
}

function visible() {
    if (!search) return rowsUnder(current);
    const query = search.toLowerCase();
    return tracksUnder('', true)
        .filter(t => [t.title, t.artist, t.album, nameOf(t.path)].some(text => text.toLowerCase().includes(query)))
        .map(t => t.path);
}

function duration(seconds) {
    return seconds > 0 ? `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}` : '';
}

/** A song's play button doubles as its loading / playing / paused indicator. */
function trackButton(path) {
    const node = button('', 'Play', () => playFrom(path));
    node.classList.add('toggle');
    node.append(element('span', {className: 'glyph', textContent: '▶'}),
        element('span', {className: 'indicator'}, element('i'), element('i'), element('i')));
    return node;
}

function renderList() {
    const rows = visible().map(path => {
        const folder = isFolder(path);
        const track = trackAt.get(path);
        const title = element('span', {className: 'cell title', textContent: folder ? `${folderIcon(path)} ${nameOf(path)}` : track.title, title: path});
        const visual = window.visualLabel?.(track?.hash);
        if (visual) {
            // Ahead of the name, where a long one can't cut it off.
            title.prepend(element('span', {className: 'visual-mark', textContent: '✨', title: `Visualization: ${visual}`}));
        }
        title.append(element('span', {className: 'saved-mark', textContent: '⬇', title: 'Saved on this device', hidden: !saved.has(track?.hash)}));
        if (search) {
            title.append(element('small', {textContent: parentOf(path) || 'Music'}));
        } else {
            const depth = path.split('/').length - (current ? current.split('/').length : 0) - 1;
            title.style.paddingLeft = `${depth * 1.5}rem`;
            const open = listOpen.has(path);
            const caret = folder ? button(open ? '▾' : '▸', open ? 'Collapse' : 'Expand', () => setOpen([path], !open))
                : element('span');
            caret.className = 'caret';
            title.prepend(caret);
        }
        const count = folder ? countUnder(path) : 0;
        const row = element('div', {className: 'row', draggable: true},
            folder ? button('▶', 'Play folder', () => playFolder(path)) : trackButton(path),
            element('span', {className: 'number', textContent: folder ? '' : track.number || ''}),
            title,
            element('span', {className: 'cell artist muted', textContent: folder ? `${count} song${count === 1 ? '' : 's'}` : track.artist}),
            element('span', {className: 'duration', textContent: folder ? '' : duration(track.seconds)}),
            button('⋯', 'Actions', node => {
                if (!selected.has(path)) select(path);
                const box = node.getBoundingClientRect();
                itemMenu(box.left, box.bottom);
            }));
        row.dataset.path = path;
        if (folder) row.dataset.folder = path;
        return row;
    });
    if (!rows.length) {
        rows.push(element('p', {className: 'empty', textContent: search ? 'No songs match.' : 'This folder is empty. Drag songs here.'}));
    }
    list.replaceChildren(...rows);
    const all = $('#expand-all');
    const below = search ? [] : foldersUnder(current);
    all.hidden = below.length === 0;
    all.textContent = below.every(path => listOpen.has(path)) ? 'Collapse all' : 'Expand all';
    markRows();
}

/** Selection and now-playing change often, so they don't rebuild the list. */
function markRows() {
    const playing = queue.items[queue.position]?.path;
    for (const row of list.querySelectorAll('.row')) {
        const path = row.dataset.path;
        row.classList.toggle('selected', selected.has(path));
        row.classList.toggle('playing', path === playing);
        row.ariaSelected = selected.has(path);
    }
    showState();
    $('#selection-bar').hidden = selected.size === 0;
    $('#selection-count').textContent = `${selected.size} selected`;
}

function render() {
    renderTree();
    renderPath();
    renderList();
}

const urlFor = folder => folder ? '?folder=' + encodeURIComponent(folder) : location.pathname;

function openFolder(folder, remember = true) {
    current = folders.has(folder) ? folder : '';
    search = searchBox.value = '';
    selected.clear();
    for (let path = parentOf(current); path !== ''; path = parentOf(path)) expanded.add(path);
    if (remember) history.pushState(null, '', urlFor(current));
    list.scrollTop = 0;
    render();
}

// ---- selection -------------------------------------------------------
function select(path, event = {}) {
    const paths = visible();
    if (event.shiftKey && paths.includes(anchor)) {
        const [a, b] = [paths.indexOf(anchor), paths.indexOf(path)].sort((x, y) => x - y);
        if (!event.ctrlKey && !event.metaKey) selected.clear();
        paths.slice(a, b + 1).forEach(p => selected.add(p));
    } else if (event.ctrlKey || event.metaKey) {
        if (!selected.delete(path)) selected.add(path);
        anchor = path;
    } else {
        selected = new Set([path]);
        anchor = path;
    }
    markRows();
}

function activate(path) {
    if (isFolder(path)) openFolder(path);
    else playFrom(path);
}

// ---- messages and dialogs --------------------------------------------
let toastTimer;

function toast(message, error = false) {
    const node = $('#toast');
    node.textContent = message;
    node.classList.toggle('error', error);
    node.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { node.hidden = true; }, error ? 7000 : 3000);
}

/** Resolves to {name, folder} when confirmed, otherwise null. */
function ask({title, ok, text = '', name = null, folder = null, exclude = []}) {
    $('#dialog-title').textContent = title;
    $('#dialog-ok').textContent = ok;
    $('#dialog-text').textContent = text;
    $('#dialog-text').hidden = text === '';
    $('#dialog-name-field').hidden = name === null;
    $('#dialog-name').required = name !== null;
    $('#dialog-name').value = name ?? '';
    $('#dialog-folder-field').hidden = folder === null;
    const options = [];
    const add = (path, depth) => {
        if (exclude.includes(path)) return;
        options.push(new Option('   '.repeat(depth) + label(path), path, false, path === folder));
        children.get(path).forEach(child => add(child, depth + 1));
    };
    add('', 0);
    $('#dialog-folder').replaceChildren(...options);
    dialog.returnValue = '';
    dialog.showModal();
    if (name !== null) $('#dialog-name').select();
    return new Promise(resolve => dialog.addEventListener('close', () => {
        resolve(dialog.returnValue === 'ok' ? {name: $('#dialog-name').value.trim(), folder: $('#dialog-folder').value} : null);
    }, {once: true}));
}

// ---- changes ---------------------------------------------------------
let saving = false;

/** moved maps a path to where it is after the change. */
async function change(body, message, moved = path => path) {
    if (saving) return false;
    saving = true;
    try {
        const send = () => fetch('/library', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-Token': $('meta[name="csrf-token"]').content
            },
            body: JSON.stringify(body)
        });
        let response = await send();
        if (response.status === 403) {
            const page = new DOMParser().parseFromString(await (await fetch('/library')).text(), 'text/html');
            const token = page.querySelector('meta[name="csrf-token"]');
            if (token) {
                $('meta[name="csrf-token"]').content = token.content;
                response = await send();
            }
        }
        const result = await response.json();
        if (!result.library?.folders) {
            toast(result.error ?? 'Could not save that change. Reload the page and try again.', true);
            return false;
        }
        index(result.library);
        if (response.ok) {
            current = moved(current);
            if (queue.source !== null) queue.source = moved(queue.source);
            queue.items.forEach(item => { item.path = moved(item.path); });
            for (const path of [...expanded]) expanded.add(moved(path));
            for (const path of [...listOpen]) listOpen.add(moved(path));
        }
        while (!folders.has(current)) current = parentOf(current);
        selected = new Set([...selected].filter(path => folders.has(path) || trackAt.has(path)));
        refreshQueue();
        savePosition(true);
        history.replaceState(null, '', urlFor(current));
        store('expanded', [...expanded]);
        render();
        toast(response.ok ? message : result.error, !response.ok);
        void keepShell();
        return response.ok;
    } catch {
        toast('Could not save that change. Reload the page and try again.', true);
        return false;
    } finally {
        saving = false;
    }
}

const describe = items => items.length === 1 ? (trackAt.get(items[0])?.title ?? nameOf(items[0])) : `${items.length} items`;

const relocate = (items, target) => path => {
    const item = items.find(item => path === item || path.startsWith(item + '/'));
    return item === undefined ? path : target(item) + path.slice(item.length);
};

async function transfer(action, items, destination) {
    items = topmost(items).filter(item => parentOf(item) !== destination);
    if (!items.length) {
        toast(`Already in ${label(destination)}.`);
        return;
    }
    if (items.some(item => isFolder(item) && within(destination, item))) {
        toast('A folder cannot be put inside itself.', true);
        return;
    }
    const moved = action === 'move' ? relocate(items, item => join(destination, nameOf(item))) : undefined;
    const message = `${action === 'move' ? 'Moved' : 'Copied'} ${describe(items)} to ${label(destination)}.`;
    await change({action, items, destination}, message, moved);
}

async function chooseDestination(action, items) {
    const verb = action === 'move' ? 'Move' : 'Copy';
    const answer = await ask({
        title: `${verb} ${describe(items)} to…`, ok: verb, folder: current,
        exclude: items.filter(isFolder)
    });
    if (answer) await transfer(action, items, answer.folder);
}

/** items, when given, go into the new folder using the "Drag to" choice. */
async function newFolder(parent, items = []) {
    const mode = dragMode();
    const answer = await ask({
        title: 'New folder', ok: 'Create', name: '',
        text: items.length ? `${describe(items)} will be ${mode === 'move' ? 'moved' : 'copied'} into it.` : `Inside ${label(parent)}.`
    });
    if (!answer?.name) return;
    if (parent) expanded.add(parent);
    const created = await change({action: 'create', destination: parent, name: answer.name}, `Created ${answer.name}.`);
    if (created && items.length) await transfer(mode, items, join(parent, answer.name));
}

async function renameFolder(folder) {
    const answer = await ask({title: 'Rename folder', ok: 'Rename', name: nameOf(folder)});
    if (!answer?.name || answer.name === nameOf(folder)) return;
    const target = join(parentOf(folder), answer.name);
    await change({action: 'rename', items: [folder], name: answer.name}, `Renamed to ${answer.name}.`, relocate([folder], () => target));
}

async function removeItems(items) {
    items = topmost(items);
    const answer = await ask({
        title: `Remove ${describe(items)}?`, ok: 'Remove',
        text: 'Only extra copies and empty folders can be removed, so every song stays in your library. Nothing is deleted from Immich.'
    });
    if (answer) await change({action: 'delete', items}, `Removed ${describe(items)}.`);
}

// ---- context menu ----------------------------------------------------
/** Sends a change as JSON, getting a fresh token if the page's has expired. */
async function send(url, body) {
    const post = () => fetch(url, {
        method: 'POST',
        headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': $('meta[name="csrf-token"]').content},
        body: JSON.stringify(body)
    });
    let response = await post();
    if (response.status === 403) {
        const page = new DOMParser().parseFromString(await (await fetch('/library')).text(), 'text/html');
        const token = page.querySelector('meta[name="csrf-token"]');
        if (token) {
            $('meta[name="csrf-token"]').content = token.content;
            response = await post();
        }
    }
    const result = await response.json();
    if (!response.ok) throw new Error(result.error ?? 'The request failed.');
    return result;
}

let menuAt = [0, 0];

function showMenu(x, y, entries) {
    menuAt = [x, y];
    menu.replaceChildren(...entries.filter(Boolean).map(entry => {
        if (entry === '-') return element('hr');
        const [text, run, detail] = entry;
        const node = element('button', {type: 'button', textContent: text, role: 'menuitem', disabled: !run});
        if (detail) node.append(element('small', {textContent: detail}));
        node.addEventListener('click', () => {
            menu.hidden = true;
            run();
        });
        return node;
    }));
    menu.hidden = false;
    menu.style.left = `${Math.max(0, Math.min(x, innerWidth - menu.offsetWidth - 4))}px`;
    menu.style.top = `${Math.max(0, Math.min(y, innerHeight - menu.offsetHeight - 4))}px`;
    menu.querySelector('button')?.focus();
}

function folderEntries(folder) {
    const real = folder !== '';
    return [
        [canResume(folder) || hasPlace(folder) ? '▶ Resume' : '▶ Play', () => playFolder(folder, false)],
        (canResume(folder) || hasPlace(folder)) && ['↺ Start over', () => playFolder(folder, undefined, true)],
        ['⤮ Shuffle play', () => playFolder(folder, true)],
        '-',
        ['Open', () => openFolder(folder)],
        real && [isPlaylist(folder) ? '✓ Playlist (remembers its place)' : '🎶 Make a playlist', () => markPlaylist(folder, !isPlaylist(folder))],
        window.visualMenu && ['✨ Visualization…', () => window.visualMenu([folder])],
        ['New folder inside…', () => newFolder(folder)],
        real && '-',
        real && ['Copy to…', () => chooseDestination('copy', [folder])],
        real && ['Move to…', () => chooseDestination('move', [folder])],
        real && ['Rename…', () => renameFolder(folder)],
        real && ['Remove copy…', () => removeItems([folder])]
    ];
}

function itemMenu(x, y) {
    const items = [...selected];
    const [first] = items;
    const one = items.length === 1;
    if (one && isFolder(first)) {
        showMenu(x, y, folderEntries(first));
        return;
    }
    showMenu(x, y, [
        one && ['▶ Play', () => playFrom(first)],
        !one && ['▶ Play selected', () => playSelected(items)],
        window.visualMenu && ['✨ Visualization…', () => window.visualMenu(items)],
        one && search && ['Show in folder', () => {
            openFolder(parentOf(first));
            select(first);
        }],
        '-',
        ['Copy to…', () => chooseDestination('copy', items)],
        ['Move to…', () => chooseDestination('move', items)],
        !search && [`New folder with ${one ? 'this' : 'these'}…`, () => newFolder(current, items)],
        ['Remove copy…', () => removeItems(items)]
    ]);
}

document.addEventListener('pointerdown', event => {
    if (!menu.contains(event.target)) menu.hidden = true;
});
addEventListener('blur', () => { menu.hidden = true; });

// ---- tree and list events --------------------------------------------
// Picking a folder closes the drawer (before the handler below redraws the tree).
tree.addEventListener('click', event => {
    if (event.target.closest('.tree-row') && !event.target.closest('.tree-caret')?.textContent) {
        tree.classList.remove('open');
        $('#tree-toggle').setAttribute('aria-expanded', 'false');
    }
});
tree.addEventListener('click', event => {
    const row = event.target.closest('.tree-row');
    if (!row) return;
    const folder = row.dataset.folder;
    if (event.target.closest('.tree-caret')?.textContent) {
        if (!expanded.delete(folder)) expanded.add(folder);
        renderTree();
    } else {
        if (children.get(folder).length) expanded.add(folder);
        openFolder(folder);
    }
    store('expanded', [...expanded]);
});
tree.addEventListener('keydown', event => {
    const row = event.target.closest('.tree-row');
    if (row && event.key === 'Enter') openFolder(row.dataset.folder);
});
tree.addEventListener('contextmenu', event => {
    const row = event.target.closest('.tree-row');
    if (!row) return;
    event.preventDefault();
    showMenu(event.clientX, event.clientY, folderEntries(row.dataset.folder));
});

list.addEventListener('click', event => {
    const row = event.target.closest('.row');
    if (row) {
        select(row.dataset.path, event);
    } else {
        selected.clear();
        markRows();
    }
    list.focus({preventScroll: true});
});
list.addEventListener('dblclick', event => {
    const row = event.target.closest('.row');
    if (row) activate(row.dataset.path);
});
list.addEventListener('contextmenu', event => {
    event.preventDefault();
    const row = event.target.closest('.row');
    if (!row) {
        showMenu(event.clientX, event.clientY, [['New folder…', () => newFolder(current)]]);
        return;
    }
    if (!selected.has(row.dataset.path)) select(row.dataset.path);
    itemMenu(event.clientX, event.clientY);
});

document.addEventListener('keydown', event => {
    if (event.key === 'Escape') menu.hidden = true;
    if (dialog.open || !menu.hidden || (event.target !== document.body && event.target !== list)) return;
    const [first] = selected;
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        const paths = visible();
        if (!paths.length) return;
        const at = paths.indexOf([...selected].at(-1));
        const step = event.key === 'ArrowDown' ? 1 : -1;
        select(paths[at < 0 ? 0 : Math.max(0, Math.min(paths.length - 1, at + step))]);
        list.querySelector('.row.selected')?.scrollIntoView({block: 'nearest'});
    } else if ((event.key === 'ArrowRight' || event.key === 'ArrowLeft') && !search && selected.size === 1 && isFolder(first)) {
        setOpen([first], event.key === 'ArrowRight');
    } else if (event.key === 'Enter' && selected.size === 1) {
        activate(first);
    } else if (event.key === 'Backspace' && !search && current !== '') {
        openFolder(parentOf(current));
    } else if (event.key === 'F2' && selected.size === 1 && isFolder(first)) {
        void renameFolder(first);
    } else if (event.key === 'Delete' && selected.size) {
        void removeItems([...selected]);
    } else if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'a') {
        selected = new Set(visible());
        markRows();
    } else if (event.key === 'Escape') {
        selected.clear();
        markRows();
    } else {
        return;
    }
    event.preventDefault();
});

// ---- drag and drop ---------------------------------------------------
let dragging = null;
const dragMode = () => $('input[name="drag-mode"]:checked').value;
const modeFor = event => event.shiftKey ? 'move' : event.ctrlKey ? 'copy' : dragMode();
const dropTarget = event => event.target.closest?.('[data-folder]');
const canDrop = folder => dragging && !dragging.some(item => isFolder(item) && within(folder, item));
const clearDrop = () => document.querySelector('.drop-target')?.classList.remove('drop-target');

document.addEventListener('dragstart', event => {
    const row = event.target.closest?.('.row, .tree-row');
    if (!row) return;
    const inList = row.classList.contains('row');
    const path = inList ? row.dataset.path : row.dataset.folder;
    if (inList && !selected.has(path)) select(path);
    dragging = inList ? [...selected] : [path];
    event.dataTransfer.effectAllowed = 'copyMove';
    event.dataTransfer.setData('text/plain', dragging.join('\n'));
    const ghost = element('div', {className: 'drag-ghost', textContent: describe(dragging)});
    document.body.append(ghost);
    event.dataTransfer.setDragImage(ghost, 10, 10);
    setTimeout(() => ghost.remove());
});
document.addEventListener('dragend', () => {
    dragging = null;
    clearDrop();
});
document.addEventListener('dragover', event => {
    const target = dropTarget(event);
    clearDrop();
    if (!target || !canDrop(target.dataset.folder)) return;
    event.preventDefault();
    event.dataTransfer.dropEffect = modeFor(event);
    target.classList.add('drop-target');
});
document.addEventListener('drop', event => {
    const target = dropTarget(event);
    clearDrop();
    if (!target || !canDrop(target.dataset.folder)) return;
    event.preventDefault();
    const items = dragging;
    dragging = null;
    void transfer(modeFor(event), items, target.dataset.folder);
});

// ---- queue -----------------------------------------------------------
const entry = track => ({path: track.path, hash: track.hash});

function shuffled(items) {
    const result = [...items];
    for (let i = result.length - 1; i > 0; i--) {
        const j = Math.floor(Math.random() * (i + 1));
        [result[i], result[j]] = [result[j], result[i]];
    }
    return result;
}

/** A folder's songs in order. With subfolders, a song copied into several plays once. */
function folderQueue(folder, deep, keep) {
    const seen = new Map();
    for (const track of tracksUnder(folder, deep)) {
        const key = deep ? track.hash : track.path;
        if (!seen.has(key) || track.path === keep) seen.set(key, entry(track));
    }
    return [...seen.values()];
}

/** The order for a new queue; when shuffling, the song at start (if any) goes first. */
function ordered(items, start) {
    if (!shuffle) return items;
    const first = items.find(item => item.path === start);
    const rest = shuffled(items.filter(item => item !== first));
    return first ? [first, ...rest] : rest;
}

function startQueue(items, source, deep, start = null) {
    if (!items.length) {
        toast(deep ? 'There are no songs here.' : 'There are no songs directly here. Include subfolders to play the ones below.', true);
        return;
    }
    items = ordered(items, start);
    stashPlace(true);
    Object.assign(queue, {items, source, deep});
    void loadTrack(Math.max(0, items.findIndex(item => item.path === start)));
}

/** The queue is kept with its order, so a shuffle survives a refresh until reshuffled. */
function saveQueue() {
    store('queue', {source: queue.source, deep: queue.deep, paths: queue.items.map(item => item.path)});
}

const isQueued = (folder, deep) => queue.source === folder && queue.deep === deep;

// ---- playlists -------------------------------------------------------
// A playlist is a folder that remembers its own place: the order, the song and the time. Play
// something else and come back, and it carries on there, on any device signed in to the account.
const unsent = new Map();    // playlist id => place still to send to the server
let placesSent = 0;

const hasPlace = folder => Boolean(places[playlists.get(folder)]?.paths);

/** Notes where the playlist being played is now. A list that played to its end starts again next time. */
function stashPlace(force = false) {
    const folder = queue.source;
    const playing = queue.items[queue.position];
    if (folder === null || !isPlaylist(folder) || !playing) return;
    const inside = path => path.slice(folder.length + 1);
    setPlace(folder, finished ? null : {
        paths: queue.items.map(item => inside(item.path)),
        current: inside(playing.path),
        time: ready ? audio.currentTime : restoreTime,
        shuffle
    }, force);
}

function setPlace(folder, place, force = true) {
    const id = playlists.get(folder);
    if (!id) return;
    // A forgotten place is kept as an empty one, so an older copy from the server can't bring it back.
    places[id] = {...(place ?? {paths: null}), savedAt: Date.now()};
    store('places', places);
    unsent.set(id, places[id]);
    if (force || Date.now() - placesSent > 15000) pushPlaces();
}

/** Sends places to the server; final is for a page being closed, which can't wait for answers. */
function pushPlaces(final = false) {
    placesSent = Date.now();
    for (const [id, place] of [...unsent]) {
        unsent.delete(id);
        const body = {id, place: place.paths ? place : null};
        const retry = () => { if (!unsent.has(id)) unsent.set(id, place); };
        if (final) {
            fetch('/places', {
                method: 'POST', keepalive: true, body: JSON.stringify(body),
                headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': $('meta[name="csrf-token"]').content}
            }).catch(() => {});
        } else {
            send('/places', body).catch(error => { if (!/no longer in the library/.test(error.message)) retry(); });
        }
    }
}

/** Picks a playlist up where it was left; false when there is nowhere to pick up. */
function resumePlaylist(folder) {
    const place = places[playlists.get(folder)];
    if (!place?.paths) return false;
    const songs = new Map(folderQueue(folder, true).map(item => [item.path, item]));
    const items = place.paths.map(path => songs.get(join(folder, path))).filter(Boolean);
    const at = items.findIndex(item => item.path === join(folder, place.current));
    if (at < 0) return false;
    // Songs added to the playlist since go on the end.
    const have = new Set(items.map(item => item.path));
    const added = [...songs.values()].filter(item => !have.has(item.path));
    stashPlace(true);
    shuffle = place.shuffle === true;
    store('shuffle', shuffle);
    $('#shuffle-toggle').ariaPressed = shuffle;
    Object.assign(queue, {items: items.concat(shuffle ? shuffled(added) : added), source: folder, deep: true});
    void loadTrack(at, Number.isFinite(place.time) ? place.time : 0);
    return true;
}

function playlistStatus(folder) {
    const playing = queue.items[queue.position];
    if (queue.source === folder && playing && !finished) return !loading && ready && !audio.paused ? 'Now playing' : 'Paused here';
    const place = places[playlists.get(folder)];
    if (!place?.paths) return 'From the start';
    return `Resume at ${trackAt.get(join(folder, place.current))?.title ?? nameOf(place.current)}`;
}

async function markPlaylist(folder, on) {
    const done = await change({action: 'playlist', items: [folder], name: on ? 'on' : 'off'},
        on ? `${label(folder)} is a playlist now. It remembers where you leave it.` : `${label(folder)} is no longer a playlist.`);
    if (done && queue.source === folder) {
        queue.deep = deepFor(folder);
        refreshQueue();
        savePosition(true);
    }
}

/** Every playlist, with where each was left, to go straight to one. */
function playlistMenu(x, y) {
    const all = [...playlists.keys()].sort((a, b) => collator.compare(nameOf(a), nameOf(b)));
    showMenu(x, y, all.length
        ? all.map(folder => [`🎶 ${label(folder)}`, () => openFolder(folder),
            `${parentOf(folder) ? parentOf(folder) + ' · ' : ''}${playlistStatus(folder)}`])
        : [['No playlists yet. Right-click a folder and choose Make a playlist.', null]]);
}

/** Play carries on when the current song is one this folder would play. */
function canResume(folder) {
    const playing = queue.items[queue.position];
    return Boolean(playing) && !finished
        && (deepFor(folder) ? within(playing.path, folder) : parentOf(playing.path) === folder);
}

function resume() {
    if (loading) wantsPlayback = true;
    else if (!ready) void loadTrack(queue.position, restoreTime);
    else if (audio.paused) void playAudio();
}

/** Carries on with the current song, with the rest of this folder's songs around it. */
function resumeIn(folder) {
    const playing = queue.items[queue.position];
    const deep = deepFor(folder);
    if (queue.source !== null && !isQueued(folder, deep)) {
        stashPlace(true);
        const items = ordered(folderQueue(folder, deep, playing.path), playing.path);
        const position = items.findIndex(item => item.path === playing.path);
        items[position] = playing;
        Object.assign(queue, {items, position, source: folder, deep});
        updatePlayer();
        renderTree();
        savePosition(true);
    }
    resume();
}

/** random: true shuffles afresh; fromStart skips picking up where it left off. */
function playFolder(folder, random, fromStart = false) {
    const deep = deepFor(folder);
    if (random !== true && !fromStart && canResume(folder)) {
        resumeIn(folder);
        return;
    }
    if (isPlaylist(folder)) {
        if (fromStart || random === true) setPlace(folder, null);
        else if (resumePlaylist(folder)) return;
    }
    if (random !== undefined) setShuffle(random);
    if (fromStart && isQueued(folder, deep)) void loadTrack(0);
    else startQueue(folderQueue(folder, deep), folder, deep);
}

function playFrom(path) {
    if (queue.items[queue.position]?.path === path) {
        if (loading || !ready || audio.paused) resume();
        else audio.pause();
    } else if (search) {
        startQueue(visible().map(p => entry(trackAt.get(p))), null, false, path);
    } else {
        // With subfolders included, the open folder is the playlist, so it carries on past the song's own folder.
        const deep = deepFor(current);
        const folder = deep && within(path, current) ? current : parentOf(path);
        const at = queue.items.findIndex(item => item.path === path);
        if (at > -1 && isQueued(folder, deep)) void loadTrack(at);
        else startQueue(folderQueue(folder, deep, path), folder, deep, path);
    }
}

function playSelected(items) {
    const tracks = topmost(items).flatMap(item => isFolder(item) ? tracksUnder(item, subfolders.checked) : [trackAt.get(item)]);
    startQueue(tracks.map(entry), null, false);
}

/** Rebuild the queue after the library or the subfolder choice changes; the current song plays on. */
function refreshQueue() {
    const playing = queue.items[queue.position];
    if (!playing) return;
    if (queue.source !== null && folders.has(queue.source)) {
        const fresh = new Map(folderQueue(queue.source, queue.deep, playing.path).map(item => [item.path, item]));
        if (shuffle) {
            const kept = queue.items.filter(item => fresh.delete(item.path) || item === playing);
            queue.items = kept.concat(shuffled([...fresh.values()]));
        } else {
            const items = [...fresh.values()];
            const at = items.findIndex(item => item.path === playing.path);
            if (at < 0) items.splice(Math.min(queue.position, items.length), 0, playing);
            else items[at] = playing;
            queue.items = items;
        }
    } else {
        queue.source = null;
        queue.items = queue.items.filter(item => item === playing || trackAt.has(item.path));
    }
    queue.position = queue.items.indexOf(playing);
    updatePlayer();
}

function setShuffle(on) {
    const changed = on !== shuffle;
    shuffle = on;
    store('shuffle', on);
    $('#shuffle-toggle').ariaPressed = on;
    const playing = queue.items[queue.position];
    if (!changed || !playing) return;
    if (on) {
        queue.items = ordered(queue.items, playing.path);
    } else {
        const order = new Map(tracksUnder('', true).map((track, i) => [track.path, i]));
        if (queue.source !== null) tracksUnder(queue.source, queue.deep).forEach((track, i) => order.set(track.path, i));
        queue.items.sort((a, b) => order.get(a.path) - order.get(b.path));
    }
    queue.position = queue.items.findIndex(item => item.path === playing.path);
    updatePlayer();
}

// ---- player ----------------------------------------------------------
let mediaUrl = null;
let request = null;
let restoreTime = 0;
let ready = false;
let wantsPlayback = false;
let lastSaved = 0;
let loading = false;
let finished = false;        // the last song of the queue has played out

const STATES = {
    loading: {text: 'Loading…', action: 'Loading'},
    playing: {text: 'Playing', action: 'Pause'},
    paused: {text: 'Paused', action: 'Resume'},
    failed: {text: 'Could not load', action: 'Try again'}
};

/** Whether the main button works the current song, rather than starting what's on screen. */
function controlsPlayer() {
    const playing = queue.items[queue.position];
    if (!search) return canResume(current);
    return Boolean(playing) && !finished && queue.source === null && visible().includes(playing.path);
}

/** The album tag, or else the folder the song is in. */
const albumOf = path => trackAt.get(path)?.album || nameOf(parentOf(path));

/** Marks the current song in the list and the player bar. */
function showState() {
    const playing = queue.items[queue.position];
    const state = !playing ? '' : loading ? 'loading' : !ready ? 'failed' : audio.paused ? 'paused' : 'playing';
    for (const row of list.querySelectorAll('.row')) {
        const toggle = row.querySelector('.toggle');
        if (!toggle) continue;
        const mine = state !== '' && row.dataset.path === playing.path;
        if (mine) row.dataset.state = state;
        else delete row.dataset.state;
        toggle.title = mine ? STATES[state].action : 'Play';
        toggle.ariaLabel = toggle.title;
    }
    const main = !controlsPlayer() ? (!search && hasPlace(current) ? '▶ Resume' : '▶ Play') : state === 'loading' ? 'Loading…' : state === 'playing' ? '⏸ Pause' : '▶ Resume';
    $('#play-folder').textContent = main;
    $('#start-over').disabled = search !== '' || !(canResume(current) || hasPlace(current));
    document.dispatchEvent(new Event('playerchange'));
    const bar = $('#play-state');
    bar.hidden = state === '';
    if (state === '') return;
    bar.dataset.state = state;
    // Only write on a change, so screen readers hear each state once.
    if ($('#play-state-text').textContent !== STATES[state].text) $('#play-state-text').textContent = STATES[state].text;
}

function updatePlayer() {
    const playing = queue.items[queue.position];
    if (!playing) return;
    const track = trackAt.get(playing.path);
    const title = track?.title ?? nameOf(playing.path);
    const album = albumOf(playing.path);
    // Car displays often show only the title line, so the album goes in it as well.
    const heading = album ? `${album} - ${title}` : title;
    document.title = `${heading} · musich`;
    $('#now-playing').textContent = track?.artist ? `${title} · ${track.artist}` : title;
    const source = $('#queue-source');
    source.hidden = false;
    source.textContent = `${queue.position + 1} of ${queue.items.length}`
        + (queue.source === null ? '' : ` in ${label(queue.source)}${queue.deep ? ' and subfolders' : ''}`);
    $('#previous-track').disabled = !loop && queue.position <= 0;
    $('#next-track').disabled = !loop && queue.position >= queue.items.length - 1;
    saveQueue();
    if ('mediaSession' in navigator) {
        navigator.mediaSession.metadata = new MediaMetadata({title: heading, artist: track?.artist ?? '', album});
    }
    markRows();
}

function savePosition(force = false) {
    const playing = queue.items[queue.position];
    if (!playing || (!force && Date.now() - lastSaved < 1000)) return;
    lastSaved = Date.now();
    store('playback', {
        folder: queue.source ?? parentOf(playing.path),
        deep: queue.deep,
        path: playing.path,
        hash: playing.hash,
        time: ready ? audio.currentTime : restoreTime,
        playing: wantsPlayback,
        finished
    });
    stashPlace(force);
}

/** Song buttons stop their clicks from reaching this, and start playback themselves. */
function resumeOnTouch() {
    document.removeEventListener('click', resumeOnTouch);
    if (ready && audio.paused) void playAudio();
}

async function playAudio() {
    try {
        await audio.play();
        $('#resume-track').hidden = true;
    } catch (error) {
        if (error.name !== 'NotAllowedError') return;
        $('#resume-track').hidden = false;
        toast('Your browser blocked autoplay. Click anywhere to carry on.');
        document.addEventListener('click', resumeOnTouch);
    }
}

/** auto: the player moved on by itself, so a song that can't load is skipped for a saved one. */
async function loadTrack(position, time = 0, shouldPlay = true, auto = false) {
    if (position < 0 || position >= queue.items.length) return;
    request?.abort();
    const pending = new AbortController();
    request = pending;
    ready = false;
    loading = true;
    audio.pause();
    audio.removeAttribute('src');
    audio.load();
    if (mediaUrl) URL.revokeObjectURL(mediaUrl);
    mediaUrl = null;
    queue.position = position;
    restoreTime = time;
    wantsPlayback = shouldPlay;
    finished = false;
    $('#resume-track').hidden = true;
    updatePlayer();
    renderTree();
    savePosition(true);
    try {
        const {hash} = queue.items[position];
        let blob = await cachedAudio(hash);
        if (!blob) {
            blob = await downloadAudio(hash, pending.signal);
            if (keepPlayed) keepAudio(hash, blob).catch(() => toast('Could not keep this song. The device may be out of space.', true));
        }
        if (pending.signal.aborted) return;
        mediaUrl = URL.createObjectURL(blob);
        audio.src = mediaUrl;
        audio.addEventListener('loadedmetadata', () => {
            if (pending.signal.aborted) return;
            if (restoreTime > 0) audio.currentTime = Math.min(restoreTime, Math.max(0, audio.duration - 0.1));
            ready = true;
            loading = false;
            showState();
            if (wantsPlayback) void playAudio();
            else $('#resume-track').hidden = false;
        }, {once: true, signal: pending.signal});
        audio.load();
    } catch {
        if (pending.signal.aborted) return;
        loading = false;
        showState();
        saved.delete(queue.items[position].hash);   // so a looping queue doesn't retry it forever
        const after = queue.items.map((_, i) => around(position + 1 + i)).filter(i => i < queue.items.length);
        const later = auto ? after.find(i => saved.has(queue.items[i].hash)) ?? -1 : -1;
        if (later > -1) void loadTrack(later, 0, shouldPlay, true);
        else toast('Could not load this song. Press its play button to try again.', true);
    }
}

/** With Loop on the queue goes round and round; otherwise it stops at its ends. */
const around = position => loop && queue.items.length ? (position + queue.items.length) % queue.items.length : position;
const previous = () => void loadTrack(around(queue.position - 1));
const next = () => void loadTrack(around(queue.position + 1), 0, true, true);
$('#previous-track').addEventListener('click', previous);
$('#next-track').addEventListener('click', next);
$('#resume-track').addEventListener('click', () => void playAudio());
$('#shuffle-toggle').addEventListener('click', () => setShuffle(!shuffle));
$('#loop-toggle').addEventListener('click', () => {
    loop = !loop;
    store('loop', loop);
    $('#loop-toggle').ariaPressed = loop;
    updatePlayer();
});
$('#queue-source').addEventListener('click', () => {
    const playing = queue.items[queue.position];
    if (trackAt.has(playing.path)) openFolder(parentOf(playing.path));
});
if ('mediaSession' in navigator) {
    navigator.mediaSession.setActionHandler('previoustrack', previous);
    navigator.mediaSession.setActionHandler('nexttrack', next);
    navigator.mediaSession.setActionHandler('play', resume);
    navigator.mediaSession.setActionHandler('pause', () => audio.pause());
}
audio.addEventListener('play', () => {
    wantsPlayback = true;
    finished = false;
    $('#resume-track').hidden = true;
    savePosition(true);
});
audio.addEventListener('pause', () => {
    if (!ready || audio.ended) return;
    wantsPlayback = false;
    savePosition(true);
});
audio.addEventListener('timeupdate', () => savePosition());
audio.addEventListener('seeked', () => savePosition(true));
audio.addEventListener('ended', () => {
    if (loop || queue.position + 1 < queue.items.length) {
        next();
    } else {
        wantsPlayback = false;
        finished = true;
        audio.currentTime = 0;
        savePosition(true);
    }
});
for (const name of ['play', 'playing', 'pause', 'ended']) audio.addEventListener(name, showState);
addEventListener('pagehide', () => {
    savePosition(true);
    pushPlaces(true);
});

// ---- tree width ------------------------------------------------------
const splitter = $('#splitter');

function setTreeWidth(width) {
    const library = $('#library');
    if (width === null) {
        library.style.removeProperty('--tree-width');
    } else {
        width = Math.round(Math.max(120, Math.min(width, library.clientWidth * 0.7)));
        library.style.setProperty('--tree-width', `${width}px`);
    }
    store('tree-width', width);
}

splitter.addEventListener('pointerdown', event => {
    if (event.button !== 0) return;
    event.preventDefault();
    splitter.setPointerCapture(event.pointerId);
    splitter.classList.add('dragging');
});
splitter.addEventListener('pointermove', event => {
    if (splitter.hasPointerCapture(event.pointerId)) setTreeWidth(event.clientX - $('#library').getBoundingClientRect().left);
});
splitter.addEventListener('lostpointercapture', () => splitter.classList.remove('dragging'));
splitter.addEventListener('dblclick', () => setTreeWidth(null));
splitter.addEventListener('keydown', event => {
    if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
    event.preventDefault();
    setTreeWidth(tree.offsetWidth + (event.key === 'ArrowRight' ? 20 : -20));
});
const treeWidth = load('tree-width', null);
if (Number.isFinite(treeWidth)) $('#library').style.setProperty('--tree-width', `${treeWidth}px`);

// ---- toolbar ---------------------------------------------------------
// Less-used actions sit in a panel; on narrow screens the folder tree is a drawer.
function toggle(button, target, open) {
    target.classList.toggle('open', open);
    if (target.id === 'more') target.hidden = !open;
    button.setAttribute('aria-expanded', String(open));
}

const more = $('#more');
const moreToggle = $('#more-toggle');
const treeToggle = $('#tree-toggle');
moreToggle.addEventListener('click', () => toggle(moreToggle, more, more.hidden));
treeToggle.addEventListener('click', () => toggle(treeToggle, tree, !tree.classList.contains('open')));
document.addEventListener('pointerdown', event => {
    if (!more.contains(event.target) && !moreToggle.contains(event.target) && !dialog.open) toggle(moreToggle, more, false);
    if (!tree.contains(event.target) && !treeToggle.contains(event.target) && !menu.contains(event.target)) toggle(treeToggle, tree, false);
});
document.addEventListener('keydown', event => {
    if (event.key !== 'Escape') return;
    toggle(moreToggle, more, false);
    toggle(treeToggle, tree, false);
});
$('#new-folder').addEventListener('click', () => toggle(moreToggle, more, false));

// iPhones don't offer full screen to pages, so the button only shows where it works.
const fullScreen = $('#full-screen');
fullScreen.hidden = !document.fullscreenEnabled;
fullScreen.addEventListener('click', async () => {
    toggle(moreToggle, more, false);
    try {
        if (document.fullscreenElement) await document.exitFullscreen();
        else await document.documentElement.requestFullscreen({navigationUI: 'hide'});
    } catch {
        toast('This browser would not switch to full screen.', true);
    }
});
document.addEventListener('fullscreenchange', () => {
    fullScreen.textContent = document.fullscreenElement ? '⛶ Exit full screen' : '⛶ Full screen';
});
$('#start-over').addEventListener('click', () => playFolder(current, undefined, true));

function playOpen(random) {
    if (search) {
        setShuffle(random);
        playSelected(visible());
    } else {
        playFolder(current, random);
    }
}

$('#play-folder').addEventListener('click', () => {
    if (!controlsPlayer()) playOpen(false);
    else if (!loading && ready && !audio.paused) audio.pause();
    else if (search) resume();
    else resumeIn(current);
});
$('#shuffle-folder').addEventListener('click', () => playOpen(true));
// Playlists sits next to Library at the top; from another page it comes here and opens.
const navPlaylists = document.querySelector('#nav-playlists');
const openPlaylists = () => {
    const box = navPlaylists.getBoundingClientRect();
    playlistMenu(box.left, box.bottom + 4);
};
navPlaylists?.addEventListener('click', event => {
    event.preventDefault();
    openPlaylists();
});
$('#expand-all').addEventListener('click', () => {
    const below = foldersUnder(current);
    setOpen(below, !below.every(path => listOpen.has(path)));
});
$('#new-folder').addEventListener('click', () => void newFolder(current));
$('#copy-to').addEventListener('click', () => void chooseDestination('copy', [...selected]));
$('#move-to').addEventListener('click', () => void chooseDestination('move', [...selected]));
$('#remove-items').addEventListener('click', () => void removeItems([...selected]));
$('#clear-selection').addEventListener('click', () => {
    selected.clear();
    markRows();
});
subfolders.addEventListener('change', () => {
    store('subfolders', subfolders.checked);
    if (queue.source === null) return;
    queue.deep = deepFor(queue.source);
    refreshQueue();
    savePosition(true);
});
document.querySelectorAll('input[name="drag-mode"]').forEach(input =>
    input.addEventListener('change', () => store('drag', input.value)));
searchBox.addEventListener('input', () => {
    search = searchBox.value.trim();
    selected.clear();
    render();
});
const folderFromUrl = () => new URLSearchParams(location.search).get('folder');
addEventListener('popstate', () => openFolder(folderFromUrl() ?? '', false));

$('#save-offline').hidden = !offlineReady;
if (keepPlayed) void navigator.storage?.persist?.();
$('#save-offline').addEventListener('click', () => void saveOffline());
$('#clear-offline').addEventListener('click', async () => {
    const answer = await ask({title: 'Remove saved songs?', ok: 'Remove', text: 'This frees space on this device. Your library is unchanged.'});
    if (!answer) return;
    downloading?.abort();
    await caches.delete(audioCache);
    saved.clear();
    showSaved();
});

// ---- start -----------------------------------------------------------
index(JSON.parse($('#library-data').textContent));
$('#shuffle-toggle').ariaPressed = shuffle;
$('#loop-toggle').ariaPressed = loop;
const last = load('playback', null);
openFolder(folderFromUrl() ?? last?.folder ?? '', false);
if (last && trackAt.get(last.path)?.hash === last.hash) {
    const kept = load('queue', null);
    let deep = last.deep === true;
    let source = folders.has(last.folder) ? last.folder : parentOf(last.path);
    let items;
    if (kept?.paths?.includes(last.path)) {
        // The same songs in the same order; any added to the folder since go on the end.
        deep = kept.deep === true;
        source = folders.has(kept.source) ? kept.source : null;
        items = kept.paths.filter(path => trackAt.has(path)).map(path => entry(trackAt.get(path)));
        if (source !== null) {
            const have = new Set(items.map(item => deep ? item.hash : item.path));
            const added = folderQueue(source, deep).filter(item => !have.has(deep ? item.hash : item.path));
            items = items.concat(shuffle ? shuffled(added) : added);
        }
    } else {
        items = folderQueue(source, deep, last.path);
        if (!items.some(item => item.path === last.path)) {
            source = parentOf(last.path);
            items = folderQueue(source, deep, last.path);
        }
        items = ordered(items, last.path);
    }
    Object.assign(queue, {items, source, deep});
    void loadTrack(items.findIndex(item => item.path === last.path),
        Number.isFinite(last.time) ? Math.max(0, last.time) : 0, last.finished !== true);
    finished = last.finished === true;
}
if (location.hash === '#playlists' && navPlaylists) {
    history.replaceState(null, '', location.pathname + location.search);
    openPlaylists();
}
void loadSaved().then(keepShell);
