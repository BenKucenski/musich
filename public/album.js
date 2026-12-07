'use strict';

const album = document.querySelector('#album-player');
const rows = Array.from(album.querySelectorAll('.album-track'));
const audio = document.querySelector('#track-audio');
const nowPlaying = document.querySelector('#now-playing');
const previous = document.querySelector('#previous-track');
const next = document.querySelector('#next-track');
const resume = document.querySelector('#resume-track');
const errorMessage = document.querySelector('#player-error');
const storageKey = 'musich:playback:' + album.dataset.account;
let selected = -1;
let mediaUrl = null;
let request = null;
let restoreTime = 0;
let ready = false;
let wantsPlayback = false;
let lastSaved = 0;

function savePosition(force = false) {
    if (selected < 0 || (!force && Date.now() - lastSaved < 1000)) return;
    lastSaved = Date.now();
    try {
        localStorage.setItem(storageKey, JSON.stringify({
            folder: album.dataset.folder,
            path: rows[selected].dataset.path,
            hash: rows[selected].dataset.hash,
            time: ready ? audio.currentTime : restoreTime,
            playing: wantsPlayback
        }));
    } catch {
        // Playback remains usable when browser storage is disabled.
    }
}

function selectRow(index) {
    selected = index;
    rows.forEach((row, i) => {
        if (i === index) row.setAttribute('aria-current', 'true');
        else row.removeAttribute('aria-current');
    });
    nowPlaying.textContent = rows[index].querySelector('strong').textContent;
    previous.disabled = index === 0;
    next.disabled = index === rows.length - 1;
}

async function playAudio() {
    try {
        await audio.play();
        resume.hidden = true;
    } catch (error) {
        if (error.name === 'NotAllowedError') {
            resume.hidden = false;
        }
    }
}

async function loadTrack(index, time = 0, shouldPlay = true) {
    if (index < 0 || index >= rows.length) return;
    request?.abort();
    const pending = new AbortController();
    request = pending;
    ready = false;
    audio.pause();
    audio.removeAttribute('src');
    audio.load();
    if (mediaUrl) URL.revokeObjectURL(mediaUrl);
    mediaUrl = null;
    selectRow(index);
    restoreTime = time;
    wantsPlayback = shouldPlay;
    resume.hidden = true;
    errorMessage.hidden = true;
    savePosition(true);
    try {
        const response = await fetch('/audio?track=' + encodeURIComponent(rows[index].dataset.hash), {signal: pending.signal});
        if (!response.ok || !response.headers.get('Content-Type')?.startsWith('audio/mpeg')) {
            throw new Error('Could not load this track. Select it to try again.');
        }
        const blob = await response.blob();
        if (pending.signal.aborted) return;
        mediaUrl = URL.createObjectURL(blob);
        audio.src = mediaUrl;
        audio.addEventListener('loadedmetadata', () => {
            if (pending.signal.aborted) return;
            if (restoreTime > 0) audio.currentTime = Math.min(restoreTime, Math.max(0, audio.duration - 0.1));
            ready = true;
            if (wantsPlayback) void playAudio();
            else resume.hidden = false;
        }, {once: true, signal: pending.signal});
        audio.load();
    } catch (error) {
        if (pending.signal.aborted) return;
        errorMessage.textContent = error instanceof Error ? error.message : 'Could not load this track.';
        errorMessage.hidden = false;
    }
}

rows.forEach((row, index) => row.addEventListener('click', () => {
    if (selected !== index || !ready) void loadTrack(index, selected === index ? restoreTime : 0);
    else if (audio.paused) void playAudio();
    else audio.pause();
}));
previous.addEventListener('click', () => void loadTrack(selected - 1));
next.addEventListener('click', () => void loadTrack(selected + 1));
resume.addEventListener('click', () => void playAudio());
audio.addEventListener('play', () => {
    wantsPlayback = true;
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
    if (selected + 1 < rows.length) void loadTrack(selected + 1);
    else {
        wantsPlayback = false;
        audio.currentTime = 0;
        savePosition(true);
    }
});
window.addEventListener('pagehide', () => savePosition(true));

try {
    const state = JSON.parse(localStorage.getItem(storageKey));
    if (state?.folder === album.dataset.folder) {
        const index = rows.findIndex(row => row.dataset.path === state.path && row.dataset.hash === state.hash);
        if (index !== -1) void loadTrack(index, Number.isFinite(state.time) ? Math.max(0, state.time) : 0, state.playing === true);
    }
} catch {
    // A missing or invalid browser state can be ignored.
}
