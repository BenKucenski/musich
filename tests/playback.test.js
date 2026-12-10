// Playlist and resume behaviour of the library page. Run with: node --test
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const {open} = require('./browser');

// In list order: each folder's subfolders come before its own songs.
const ROCK = ['Rock/Alpha/1.mp3', 'Rock/Alpha/2.mp3', 'Rock/Beta/3.mp3', 'Rock/Beta/4.mp3', 'Rock/5.mp3'];
const SONGS = [...ROCK, 'Jazz/6.mp3'];

const rock = async () => {
    const page = await open(SONGS);
    await page.run("openFolder('Rock')");
    return page;
};

test('Play queues the folder and its subfolders in list order', async () => {
    const page = await rock();
    await page.click('#play-folder');
    assert.deepEqual(page.queued(), ROCK);
    assert.equal(page.playing(), ROCK[0]);
});

test('without subfolders only the folder\'s own songs are queued', async () => {
    const page = await rock();
    await page.includeSubfolders(false);
    await page.click('#play-folder');
    assert.deepEqual(page.queued(), ['Rock/5.mp3']);
});

test('a song copied into two subfolders plays once', async () => {
    const page = await open(['Mix/A/same.mp3', 'Mix/B/same.mp3']);
    await page.run("playFolder('Mix', false)");
    assert.equal(page.queued().length, 1);
});

test('a song started inside a subfolder carries on past that folder', async () => {
    const page = await rock();
    await page.run("playFrom('Rock/Alpha/2.mp3')");
    assert.deepEqual(page.queued(), ROCK);
    await page.finishSong();
    assert.equal(page.playing(), 'Rock/Beta/3.mp3');
});

test('the main button follows the player', async () => {
    const page = await rock();
    assert.equal(page.mainButton(), '▶ Play');
    await page.click('#play-folder');
    assert.equal(page.mainButton(), '⏸ Pause');
    await page.click('#play-folder');
    assert.equal(page.audio.paused, true);
    assert.equal(page.mainButton(), '▶ Resume');
    await page.run("openFolder('Jazz')");
    assert.equal(page.mainButton(), '▶ Play');
});

test('the main button says it is loading while a song downloads', async () => {
    const page = await rock();
    await page.click('#play-folder');
    const loaded = page.run('void loadTrack(1)');   // not waited for yet
    assert.equal(page.mainButton(), 'Loading…');
    await loaded;
    assert.equal(page.mainButton(), '⏸ Pause');
});

test('Resume carries on from the same place', async () => {
    const page = await rock();
    await page.click('#play-folder');
    await page.seek(42);
    await page.click('#play-folder');
    await page.click('#play-folder');
    assert.equal(page.audio.paused, false);
    assert.equal(page.audio.currentTime, 42);
});

test('resuming in a parent folder widens the playlist without restarting the song', async () => {
    const page = await rock();
    await page.run("playFolder('Rock/Beta', false)");
    await page.seek(30);
    await page.click('#play-folder');   // pause
    await page.click('#play-folder');   // resume, now as part of Rock
    assert.deepEqual(page.queued(), ROCK);
    assert.equal(page.playing(), 'Rock/Beta/3.mp3');
    assert.equal(page.audio.currentTime, 30);
});

test('Loop starts the playlist again at the end', async () => {
    const page = await rock();
    await page.run("playFrom('Rock/5.mp3')");
    await page.finishSong();
    assert.equal(page.playing(), ROCK[0]);
});

test('with Loop off the playlist stops at the end', async () => {
    const page = await rock();
    await page.click('#loop-toggle');
    await page.run("playFrom('Rock/5.mp3')");
    assert.equal(page.disabled('#next-track'), true);
    await page.finishSong();
    assert.equal(page.playing(), 'Rock/5.mp3');
    assert.equal(page.audio.paused, true);
    assert.equal(page.mainButton(), '▶ Play');
});

test('next and previous wrap around when looping', async () => {
    const page = await rock();
    await page.click('#play-folder');
    await page.click('#previous-track');
    assert.equal(page.playing(), 'Rock/5.mp3');
    await page.click('#next-track');
    assert.equal(page.playing(), ROCK[0]);
});

test('a shuffle holds every song once and keeps its order round the loop', async () => {
    const page = await rock();
    await page.click('#shuffle-folder');
    const order = page.queued();
    assert.deepEqual([...order].sort(), [...ROCK].sort());
    const heard = [page.playing()];
    for (let i = 0; i < order.length; i++) {
        await page.finishSong();
        heard.push(page.playing());
    }
    assert.deepEqual(heard, [...order, order[0]]);
    assert.deepEqual(page.queued(), order);
});

test('picking a song keeps the shuffled order', async () => {
    const page = await rock();
    await page.click('#shuffle-folder');
    const order = page.queued();
    await page.run(`playFrom(${JSON.stringify(order[3])})`);
    assert.deepEqual(page.queued(), order);
    assert.equal(page.playing(), order[3]);
});

test('turning shuffle off goes back to list order from the current song', async () => {
    const page = await rock();
    await page.click('#shuffle-folder');
    const playing = page.playing();
    await page.click('#shuffle-toggle');
    assert.deepEqual(page.queued(), ROCK);
    assert.equal(page.playing(), playing);
});

test('a reload resumes the same song, position and shuffled order', async () => {
    const page = await rock();
    await page.click('#shuffle-folder');
    await page.finishSong();
    await page.seek(55);
    const order = page.queued();
    const playing = page.playing();

    const again = await open(SONGS, {storage: page.storage});
    assert.deepEqual(again.queued(), order);
    assert.equal(again.playing(), playing);
    assert.equal(again.audio.currentTime, 55);
    assert.equal(again.audio.paused, false);
});

test('songs added since the last visit go on the end of the kept playlist', async () => {
    const page = await rock();
    await page.click('#shuffle-folder');
    const order = page.queued();

    const again = await open([...SONGS, 'Rock/7.mp3'], {storage: page.storage});
    assert.deepEqual(again.queued(), [...order, 'Rock/7.mp3']);
});

test('a reload after the playlist finished does not start playing', async () => {
    const page = await rock();
    await page.click('#loop-toggle');
    await page.run("playFrom('Rock/5.mp3')");
    await page.finishSong();

    const again = await open(SONGS, {storage: page.storage});
    assert.equal(again.audio.paused, true);
});

test('a failed download skips on to a song saved on the device', async () => {
    const page = await open(SONGS, {failing: hash => hash !== 'hash-4.mp3'});
    await page.run("playFolder('Rock', false); saved.add('hash-4.mp3')");
    await page.run('next()');
    assert.equal(page.playing(), 'Rock/Beta/4.mp3');
});

test('saved copies that also fail are not retried round the loop forever', async () => {
    let downloads = 0;
    // Gives up failing after 50 tries, so a regression fails this test instead of hanging it.
    const page = await open(SONGS, {failing: () => ++downloads < 50});
    await page.run("saved.add('hash-1.mp3'); saved.add('hash-2.mp3'); playFolder('Rock', false)");
    await page.run('next()');
    assert.ok(downloads < 10, `${downloads} downloads`);
});

// ---- playlists: folders that remember their own place ----
const LISTS = {playlists: {Rock: 'aaaaaaaaaaaaaaaa'}};

test('a playlist picks up where it was left after something else played', async () => {
    const page = await open(SONGS, LISTS);
    await page.run("playFolder('Rock', false)");
    await page.run('next()');
    await page.seek(42);
    await page.run("playFolder('Jazz', false)");
    assert.equal(page.playing(), 'Jazz/6.mp3');
    await page.run("openFolder('Rock')");
    assert.equal(page.mainButton(), '▶ Resume');
    await page.click('#play-folder');
    assert.equal(page.playing(), 'Rock/Alpha/2.mp3');
    assert.equal(page.audio.currentTime, 42);
    assert.deepEqual(page.queued(), ROCK);
});

test('a playlist plays its subfolders even when they are left out elsewhere', async () => {
    const page = await open(SONGS, LISTS);
    await page.includeSubfolders(false);
    await page.run("playFolder('Rock', false)");
    assert.deepEqual(page.queued(), ROCK);
});

test('Start over forgets a playlist\'s place', async () => {
    const page = await open(SONGS, LISTS);
    await page.run("playFolder('Rock', false)");
    await page.run('next()');
    await page.run("playFolder('Jazz', false)");
    await page.run("playFolder('Rock', undefined, true)");
    assert.equal(page.playing(), ROCK[0]);
});

test('a playlist that played to its end starts again from the top', async () => {
    const page = await open(SONGS, LISTS);
    await page.run('loop = false');
    await page.run("playFolder('Rock', false)");
    for (let i = 0; i < ROCK.length; i++) await page.finishSong();
    await page.run("playFolder('Jazz', false)");
    await page.run("playFolder('Rock', false)");
    assert.equal(page.playing(), ROCK[0]);
    assert.equal(page.audio.currentTime, 0);
});

test('a place saved on another device is picked up', async () => {
    const place = {paths: ROCK.map(path => path.slice(5)), current: 'Beta/3.mp3', time: 17, shuffle: false, savedAt: 1};
    const page = await open(SONGS, {...LISTS, places: {aaaaaaaaaaaaaaaa: place}});
    await page.run("playFolder('Rock', false)");
    assert.equal(page.playing(), 'Rock/Beta/3.mp3');
    assert.equal(page.audio.currentTime, 17);
});

test('a playlist\'s place is kept across a reload', async () => {
    const storage = new Map();
    const first = await open(SONGS, {...LISTS, storage});
    await first.run("playFolder('Rock', false)");
    await first.run('next()');
    await first.run("playFolder('Jazz', false)");
    const again = await open(SONGS, {...LISTS, storage});
    await again.run("playFolder('Rock', false)");
    assert.equal(again.playing(), 'Rock/Alpha/2.mp3');
});
