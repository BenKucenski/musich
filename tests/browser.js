/*
 * Just enough of a browser to run public/library.js in Node, with no packages to install.
 * The page is not drawn: elements only remember what was set on them.
 */
'use strict';

const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SCRIPT = path.join(__dirname, '..', 'public', 'library.js');

class Element extends EventTarget {
    constructor(selector = '') {
        super();
        const classes = new Set();
        Object.assign(this, {
            selector, children: [], dataset: {}, textContent: '', value: '', checked: false, hidden: false,
            disabled: false, className: '', content: '',
            style: {setProperty() {}, removeProperty() {}},
            classList: {
                add: name => classes.add(name),
                remove: name => classes.delete(name),
                contains: name => classes.has(name),
                toggle: (name, on = !classes.has(name)) => on ? classes.add(name) : classes.delete(name)
            }
        });
    }

    append(...nodes) { this.children.push(...nodes); }
    prepend(...nodes) { this.children.unshift(...nodes); }
    replaceChildren(...nodes) { this.children = nodes; }
    querySelector() { return new Element(); }
    querySelectorAll() { return []; }
    setAttribute() {}
    contains() { return false; }
    closest() { return null; }
    focus() {}
    click() { this.dispatchEvent(new Event('click')); }
}

class Audio extends Element {
    constructor() {
        super('#track-audio');
        Object.assign(this, {paused: true, ended: false, currentTime: 0, duration: 100, src: ''});
    }

    removeAttribute() { this.src = ''; }

    load() {
        this.currentTime = 0;
        this.ended = false;
        if (this.src) queueMicrotask(() => this.dispatchEvent(new Event('loadedmetadata')));
    }

    async play() {
        this.paused = false;
        this.ended = false;
        this.dispatchEvent(new Event('play'));
        this.dispatchEvent(new Event('playing'));
    }

    pause() {
        if (this.paused) return;
        this.paused = true;
        this.dispatchEvent(new Event('pause'));
    }

    /** Plays the song out. */
    finish() {
        this.paused = true;
        this.ended = true;
        this.currentTime = this.duration;
        this.dispatchEvent(new Event('ended'));
    }
}

/** Lets downloads and the audio element's events finish. */
const settle = () => new Promise(resolve => setImmediate(() => setImmediate(resolve)));

/**
 * Opens the library page.
 * songs are paths; storage is what an earlier visit left behind (pass the same Map to "reload").
 * playlists maps playlist folders to their ids, places those ids to where the server says each was left.
 */
async function open(songs, {storage = new Map(), url = '', failing = () => false, playlists = {}, places = {}} = {}) {
    const folders = new Set(['']);
    for (const song of songs) {
        const parts = song.split('/');
        for (let i = 1; i < parts.length; i++) folders.add(parts.slice(0, i).join('/'));
    }
    // The hash comes from the file name, so the same name in two folders is a copy of one song.
    const hashOf = song => 'hash-' + song.slice(song.lastIndexOf('/') + 1);
    const tracks = songs.map(song => ({
        path: song, hash: hashOf(song), title: song.slice(song.lastIndexOf('/') + 1), artist: '', album: '', number: 0, seconds: 100
    }));

    const elements = new Map();
    const audio = new Audio();
    const find = selector => {
        if (!elements.has(selector)) elements.set(selector, selector === '#track-audio' ? audio : new Element(selector));
        return elements.get(selector);
    };
    Object.assign(find('#library').dataset, {account: 'test', keepDays: '30', keepPlayed: '0', stems: '0'});
    find('#library-data').textContent = JSON.stringify({folders: [...folders], tracks, playlists, places});
    find('#include-subfolders').checked = true;

    const document = new Element('document');
    Object.assign(document, {
        querySelector: find,
        querySelectorAll: () => [],
        createElement: tag => new Element(tag),
        body: new Element('body')
    });
    const window = new EventTarget();
    const context = vm.createContext({
        document, window,
        addEventListener: window.addEventListener.bind(window),
        localStorage: {getItem: key => storage.get(key) ?? null, setItem: (key, value) => storage.set(key, String(value))},
        navigator: {},
        location: {pathname: '/library', search: url},
        history: {pushState() {}, replaceState() {}},
        URL: {createObjectURL: () => 'blob:song', revokeObjectURL() {}},
        URLSearchParams, Event, EventTarget, AbortController, Intl, setTimeout: () => 0, clearTimeout() {},
        fetch: async request => ({
            ok: !failing(decodeURIComponent(request.split('track=')[1] ?? '')),
            headers: {get: () => 'audio/mpeg'},
            blob: async () => ({})
        })
    });
    vm.runInContext(fs.readFileSync(SCRIPT, 'utf8'), context, {filename: SCRIPT});
    await settle();

    const run = async code => {
        vm.runInContext(code, context);
        await settle();
    };
    const read = code => {
        const value = vm.runInContext(`JSON.stringify(${code})`, context);
        return value === undefined ? undefined : JSON.parse(value);
    };

    return {
        audio, storage, run, read,
        playing: () => read('queue.items[queue.position]?.path ?? null'),
        queued: () => read('queue.items.map(item => item.path)'),
        mainButton: () => find('#play-folder').textContent,
        disabled: selector => find(selector).disabled,
        async click(selector) {
            find(selector).click();
            await settle();
        },
        async finishSong() {
            audio.finish();
            await settle();
        },
        async includeSubfolders(on) {
            find('#include-subfolders').checked = on;
            find('#include-subfolders').dispatchEvent(new Event('change'));
            await settle();
        },
        /** Moves to a time in the current song, as the seek bar would. */
        async seek(seconds) {
            audio.currentTime = seconds;
            audio.dispatchEvent(new Event('seeked'));
            await settle();
        }
    };
}

module.exports = {open};
