/*
 * The two full-screen views: car mode (large, still, three big buttons) and the visualizer.
 * Loaded after library.js and the mixer. The visualizer is for parked or at-home use, so it
 * watches the device's location and gives way to car mode when it sees movement.
 */
'use strict';

(() => {
    const car = $('#car');
    const view = $('#visualizer');
    const canvas = $('#visual');
    const paint = canvas.getContext('2d');
    const isOpen = () => !car.hidden || !view.hidden;

    // ---- screen and full screen --------------------------------------
    let lock = null;
    let ownFullScreen = false;

    async function keepAwake() {
        if (!isOpen()) {
            await lock?.release().catch(() => {});
            lock = null;
        } else if ((!lock || lock.released) && document.visibilityState === 'visible') {
            lock = await navigator.wakeLock?.request('screen').catch(() => null);
        }
    }

    function enterFullScreen() {
        if (!document.fullscreenEnabled || document.fullscreenElement) return;
        ownFullScreen = true;
        document.documentElement.requestFullscreen({navigationUI: 'hide'}).catch(() => { ownFullScreen = false; });
    }

    function leaveFullScreen() {
        if (isOpen() || !ownFullScreen) return;
        ownFullScreen = false;
        if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
    }

    document.addEventListener('visibilitychange', () => void keepAwake());

    // ---- car mode ----------------------------------------------------
    function showCar() {
        const playing = queue.items[queue.position];
        const track = playing && trackAt.get(playing.path);
        $('#car-album').textContent = playing ? albumOf(playing.path) : '';
        $('#car-title').textContent = playing ? track?.title ?? nameOf(playing.path) : 'Nothing playing';
        $('#car-artist').textContent = track?.artist ?? '';
        const on = playing && !loading && ready && !audio.paused;
        const play = $('#car-play');
        play.textContent = loading ? '…' : on ? '⏸' : '▶';
        play.ariaLabel = loading ? 'Loading' : on ? 'Pause' : 'Play';
        $('#car-previous').disabled = $('#previous-track').disabled;
        $('#car-next').disabled = $('#next-track').disabled;
        $('#car-shuffle').ariaPressed = shuffle;
        $('#car-loop').ariaPressed = loop;
    }

    function openCar(full = true) {
        car.hidden = false;
        store('car', true);
        showCar();
        if (full) enterFullScreen();
        void keepAwake();
    }

    function closeCar() {
        car.hidden = true;
        store('car', false);
        leaveFullScreen();
        void keepAwake();
    }

    document.addEventListener('playerchange', () => { if (!car.hidden) showCar(); });
    audio.addEventListener('timeupdate', () => { $('#car-progress').value = audio.currentTime / audio.duration || 0; });
    $('#car-play').addEventListener('click', () => {
        if (!queue.items[queue.position]) playOpen(false);
        else if (!loading && ready && !audio.paused) audio.pause();
        else resume();
    });
    $('#car-previous').addEventListener('click', previous);
    $('#car-next').addEventListener('click', next);
    for (const name of ['shuffle', 'loop']) {
        $(`#car-${name}`).addEventListener('click', () => {
            $(`#${name}-toggle`).click();
            showCar();
        });
    }
    $('#car-exit').addEventListener('click', closeCar);
    $('#car-open').addEventListener('click', () => {
        toggle(moreToggle, more, false);
        openCar();
    });

    // ---- movement ----------------------------------------------------
    const MOVING = 8.9;                 // metres a second, about 20 mph
    const STILL_FOR = 2 * 60 * 1000;    // so a stop light doesn't bring the visualizer back
    let watch = null;
    let before = null;
    let waiting = null;

    const movedRecently = () => Date.now() - Number(load('moved', 0)) < STILL_FOR;

    function metres(a, b) {
        const rad = Math.PI / 180;
        const x = (b.longitude - a.longitude) * rad * Math.cos((a.latitude + b.latitude) / 2 * rad);
        const y = (b.latitude - a.latitude) * rad;
        return Math.hypot(x, y) * 6371000;
    }

    /** The device's own speed if it reports one, otherwise what two clearly separate fixes imply. */
    function speedOf({coords, timestamp}) {
        let speed = coords.speed;
        if (!Number.isFinite(speed) && before) {
            const distance = metres(before.coords, coords);
            const seconds = (timestamp - before.timestamp) / 1000;
            speed = seconds > 0 && distance > before.coords.accuracy + coords.accuracy ? distance / seconds : 0;
        }
        if (!before || timestamp - before.timestamp > 5000) before = {coords, timestamp};
        return coords.accuracy < 150 ? speed ?? 0 : 0;
    }

    function stopWatching() {
        if (watch !== null) navigator.geolocation.clearWatch(watch);
        watch = before = null;
        clearTimeout(waiting);
    }

    function unknownMovement() {
        if (view.hidden || running) return;
        toast('Location is unavailable, so movement can’t be detected. Only use the visualizer when you are not driving.', true);
        start();
    }

    function startWatching() {
        if (!navigator.geolocation) {
            unknownMovement();
            return;
        }
        waiting = setTimeout(unknownMovement, 12000);
        watch = navigator.geolocation.watchPosition(position => {
            if (speedOf(position) > MOVING) {
                store('moved', Date.now());
                closeVisualizer(false);
                openCar(false);
                toast('You’re moving, so the visualizer is off.', true);
            } else if (!running) {
                start();
            }
        }, unknownMovement, {enableHighAccuracy: true, maximumAge: 5000, timeout: 10000});
    }

    // ---- visualizer --------------------------------------------------
    let running = false;
    let frame = 0;
    let tap = null;
    // Which visualization each song uses. Saved ones were chosen on purpose; the others
    // note what was last used for the song. Songs with neither get the last one picked.
    const KEYS = ['bars', 'scope', 'tunnel', 'starburst', 'starfield', 'hippy', 'stems'];
    let visuals = JSON.parse($('#visuals-data').textContent);
    let last = load('visual', 'bars');
    let mode = 0;
    let picked = false;          // by hand just now, rather than by the song
    let shownHash = null;
    let noteTimer;
    let wave = new Uint8Array(2048);
    let spectrum = new Uint8Array(1024);
    let peaks = [];
    let stars = [];
    let hintTimer;
    const COLORS = {vocals: '#ff7ac6', drums: '#ffd166', bass: '#6ea8ff', other: '#7ee0a1', guitar: '#ff9f5a', piano: '#c9bcff'};

    /** 0 to 1 for part of the spectrum, from one analyser. */
    function band(analyser, from, to) {
        analyser.getByteFrequencyData(spectrum);
        const hz = analyser.context.sampleRate / analyser.fftSize;
        const first = Math.floor(from / hz);
        const last = Math.max(first + 1, Math.ceil(to / hz));
        let sum = 0;
        for (let i = first; i < last; i++) sum += spectrum[i];
        return sum / (last - first) / 255;
    }

    /** Drums, bass and vocals as heard in their stems, or guessed from frequencies without them. */
    function energy() {
        const of = (name, from, to) => band(tap.stems.get(name) ?? tap.mix, from, to);
        return {drums: of('drums', 40, 150), bass: of('bass', 40, 300), vocals: of('vocals', 300, 3000)};
    }

    /** Logarithmic bars, so the low end doesn't crowd into the first few. */
    function levels(count) {
        tap.mix.getByteFrequencyData(spectrum);
        const hz = tap.mix.context.sampleRate / tap.mix.fftSize;
        return Array.from({length: count}, (_, i) => {
            const from = Math.floor(40 * 400 ** (i / count) / hz);
            const to = Math.max(from + 1, Math.floor(40 * 400 ** ((i + 1) / count) / hz));
            let top = 0;
            for (let bin = from; bin < to; bin++) top = Math.max(top, spectrum[bin]);
            return top / 255;
        });
    }

    function line(analyser, middle, height, color, width = 3) {
        analyser.getByteTimeDomainData(wave);
        paint.beginPath();
        for (let i = 0; i < wave.length; i += 4) {
            const x = i / (wave.length - 4) * canvas.width;
            const y = middle + (wave[i] - 128) / 128 * height;
            if (i) paint.lineTo(x, y);
            else paint.moveTo(x, y);
        }
        paint.strokeStyle = color;
        paint.lineWidth = width;
        paint.stroke();
    }

    function fade(alpha) {
        paint.fillStyle = `rgba(0, 0, 0, ${alpha})`;
        paint.fillRect(0, 0, canvas.width, canvas.height);
    }

    // ---- hippy mode --------------------------------------------------
    // Needs the stems: vocals grow the flowers, bass swirls everything already on screen,
    // drums send out rainbow rings and the other instruments draw the kaleidoscope.
    let blooms = [];
    let rings = [];
    let usual = 0;               // the drums' recent loudness, to pick out the hits
    let lastHit = 0;
    let voice = 0;

    /** 0 to 1 loudness of a stem. */
    function loudness(analyser) {
        if (!analyser) return 0;
        analyser.getByteTimeDomainData(wave);
        let sum = 0;
        for (const sample of wave) sum += (sample - 128) ** 2;
        return Math.min(1, Math.sqrt(sum / wave.length) / 40);
    }

    function flower(x, y, size, turn, hue, petals = 8) {
        paint.save();
        paint.translate(x, y);
        paint.rotate(turn);
        paint.fillStyle = `hsl(${hue} 100% 62%)`;
        for (let i = 0; i < petals; i++) {
            paint.rotate(Math.PI * 2 / petals);
            paint.beginPath();
            paint.ellipse(size * .58, 0, size * .46, size * .25, 0, 0, Math.PI * 2);
            paint.fill();
        }
        paint.fillStyle = `hsl(${hue + 180} 100% 60%)`;
        paint.beginPath();
        paint.arc(0, 0, size * .27, 0, Math.PI * 2);
        paint.fill();
        paint.restore();
    }

    function hippy() {
        if (!tap.stems.size) {
            fade(1);
            paint.fillStyle = '#eee';
            paint.textAlign = 'center';
            paint.font = `${Math.round(Math.min(canvas.width / 24, canvas.height / 16))}px system-ui`;
            const lines = $('#library').dataset.stems === '1'
                ? ['Hippy mode needs stems.', 'Split this song in EQ, or wait while they load.']
                : ['Hippy mode needs stems.', 'Turn on stem splitting in Settings.'];
            lines.forEach((text, i) => paint.fillText(text, canvas.width / 2, canvas.height * (.45 + i * .1)));
            paint.textAlign = 'start';
            return;
        }
        const {width, height} = canvas;
        const size = Math.min(width, height);
        const time = performance.now() / 1000;
        const bass = loudness(tap.stems.get('bass'));
        const drums = loudness(tap.stems.get('drums'));
        voice += (loudness(tap.stems.get('vocals')) - voice) * .2;

        // Bass: the last frame comes back turned and stretched, which smears into swirls.
        paint.save();
        paint.translate(width / 2, height / 2);
        paint.rotate(Math.sin(time / 7) * (.006 + bass * .035));
        paint.scale(1.008 + bass * .035, 1.008 + bass * .035);
        paint.globalAlpha = .93;
        paint.drawImage(canvas, -width / 2, -height / 2);
        paint.restore();
        fade(.09);

        // Drums: a ring on each hit, no more than a few a second.
        if (drums > .08 && drums > usual * 1.25 && time - lastHit > .25) {
            rings.push({radius: size * .08, hue: time * 90 % 360});
            lastHit = time;
        }
        usual += (drums - usual) * .08;
        rings = rings.filter(ring => ring.radius < Math.hypot(width, height) / 2);
        for (const ring of rings) {
            ring.radius += size * .012;
            for (let i = 0; i < 5; i++) {
                paint.beginPath();
                paint.arc(width / 2, height / 2, ring.radius + i * size * .012, 0, Math.PI * 2);
                paint.strokeStyle = `hsl(${ring.hue + i * 55} 100% 55% / .7)`;
                paint.lineWidth = size * .009;
                paint.stroke();
            }
        }

        // Everything else: each instrument's wave, mirrored round the middle.
        const others = [...tap.stems].filter(([name]) => !['vocals', 'drums', 'bass'].includes(name));
        others.forEach(([, analyser], n) => {
            analyser.getByteTimeDomainData(wave);
            for (let arm = 0; arm < 8; arm++) {
                paint.save();
                paint.translate(width / 2, height / 2);
                paint.rotate(arm * Math.PI / 4 + time * (n % 2 ? -.15 : .15));
                if (arm % 2) paint.scale(1, -1);
                paint.beginPath();
                for (let i = 0; i < 512; i += 8) paint.lineTo(size * (.12 + i / 1100), (wave[i] - 128) / 128 * size * .25);
                paint.strokeStyle = `hsl(${time * 40 + n * 90 + arm * 12} 100% 65%)`;
                paint.lineWidth = 2;
                paint.stroke();
                paint.restore();
            }
        });

        // Vocals: flower power. A big bloom in the middle, and small ones that float off while singing.
        if (voice > .12 && blooms.length < 40 && Math.random() < voice * .3) {
            const angle = Math.random() * Math.PI * 2;
            blooms.push({angle, distance: size * .18, size: size * (.02 + Math.random() * .05), hue: Math.random() * 360, life: 1});
        }
        blooms = blooms.filter(bloom => (bloom.life -= .006) > 0);
        for (const bloom of blooms) {
            bloom.distance += size * .003;
            bloom.angle += .004;
            flower(width / 2 + Math.cos(bloom.angle) * bloom.distance, height / 2 + Math.sin(bloom.angle) * bloom.distance,
                bloom.size * bloom.life * (1 + voice), time + bloom.angle, bloom.hue, 6);
        }
        flower(width / 2, height / 2, size * (.07 + voice * .22), time * .3, time * 30 % 360, 10);
        flower(width / 2, height / 2, size * (.04 + voice * .12), -time * .5, (time * 30 + 120) % 360);
    }

    const MODES = [
        ['Spectrum bars', () => {
            const {width, height} = canvas;
            const count = width < 600 ? 24 : 48;
            fade(1);
            const colors = paint.createLinearGradient(0, height, 0, 0);
            colors.addColorStop(0, '#00c853');
            colors.addColorStop(.6, '#ffeb3b');
            colors.addColorStop(1, '#ff1744');
            levels(count).forEach((level, i) => {
                const x = i * width / count;
                const tall = level * height * .9;
                paint.fillStyle = colors;
                for (let y = 0; y < tall; y += 10) paint.fillRect(x, height - y - 8, width / count - 3, 8);
                peaks[i] = Math.max(tall, (peaks[i] ?? 0) - height / 200);
                paint.fillStyle = '#eee';
                paint.fillRect(x, height - peaks[i] - 12, width / count - 3, 4);
            });
        }],
        ['Oscilloscope', () => {
            fade(.35);
            line(tap.mix, canvas.height / 2, canvas.height * .4, '#39ff6a');
        }],
        ['Tunnel', () => {
            const {width, height} = canvas;
            const {drums, bass, vocals} = energy();
            paint.save();
            paint.translate(width / 2, height / 2);
            paint.rotate(.004 + bass * .03);
            paint.scale(1.02 + drums * .06, 1.02 + drums * .06);
            paint.drawImage(canvas, -width / 2, -height / 2);
            paint.restore();
            fade(.08);
            line(tap.stems.get('vocals') ?? tap.mix, height / 2, height * (.1 + vocals * .25), `hsl(${performance.now() / 40 % 360} 100% 65%)`);
        }],
        ['Starburst', () => {
            const {width, height} = canvas;
            const {drums, bass} = energy();
            const size = Math.min(width, height);
            fade(.4);
            paint.save();
            paint.translate(width / 2, height / 2);
            paint.rotate(performance.now() / 6000);
            const bars = levels(60);
            bars.concat([...bars].reverse()).forEach((level, i, all) => {
                paint.save();
                paint.rotate(i / all.length * Math.PI * 2);
                paint.fillStyle = `hsl(${i * 3 + bass * 120} 90% 60%)`;
                paint.fillRect(size * (.12 + drums * .06), -2, level * size * .34, 4);
                paint.restore();
            });
            paint.restore();
        }],
        ['Starfield', () => {
            const {width, height} = canvas;
            const {drums, bass, vocals} = energy();
            if (!stars.length) stars = Array.from({length: 400}, () => ({x: Math.random() - .5, y: Math.random() - .5, z: Math.random()}));
            fade(.45);
            for (const star of stars) {
                star.z -= .002 + drums * .03;
                if (star.z <= .02) Object.assign(star, {x: Math.random() - .5, y: Math.random() - .5, z: 1});
                const size = (1 - star.z) * (3 + bass * 6);
                paint.fillStyle = `hsl(${220 + vocals * 160} 90% ${65 + vocals * 30}%)`;
                paint.fillRect(width / 2 + star.x / star.z * width / 2, height / 2 + star.y / star.z * height / 2, size, size);
            }
        }],
        ['Hippy mode', hippy],
        ['Stems', () => {
            const {width, height} = canvas;
            fade(.5);
            // Without stems these are the low, middle and high parts of the mix.
            const lanes = tap.stems.size ? [...tap.stems] : [['bass', null], ['vocals', null], ['drums', null]];
            lanes.forEach(([name, analyser], i) => {
                const tall = height / lanes.length;
                const color = COLORS[name] ?? '#c9bcff';
                if (analyser) {
                    line(analyser, tall * (i + .5), tall * .9, color);
                } else {
                    const level = band(tap.mix, ...[[40, 250], [300, 3000], [4000, 14000]][i]);
                    paint.fillStyle = color;
                    paint.fillRect(0, tall * (i + .5) - level * tall * .4, width * level, level * tall * .8);
                }
                paint.fillStyle = color;
                paint.font = `${Math.round(height / 40)}px system-ui`;
                paint.fillText(analyser ? name : ['low', 'middle', 'high'][i], 12, tall * i + height / 30 + 4);
            });
        }]
    ];

    function draw() {
        frame = requestAnimationFrame(draw);
        const scale = Math.min(devicePixelRatio, 1.5);
        const width = Math.round(canvas.clientWidth * scale);
        const height = Math.round(canvas.clientHeight * scale);
        if (canvas.width !== width || canvas.height !== height) Object.assign(canvas, {width, height});
        tap = window.mixerTap();
        if (!tap) return;
        // A playlist left running shows the tunnel rather than a notice while a song has no stems.
        const waitingForStems = KEYS[mode] === 'hippy' && !picked && !tap.stems.size;
        MODES[waitingForStems ? KEYS.indexOf('tunnel') : mode][1]();
    }

    function start() {
        running = true;
        clearTimeout(waiting);
        $('#visual-status').textContent = '';
        draw();
    }

    const hashNow = () => queue.items[queue.position]?.hash ?? null;
    const nameFor = key => MODES[KEYS.indexOf(key)]?.[0];

    function showMode(next) {
        $('#visual-save').ariaPressed = Boolean(visuals[shownHash]?.saved && visuals[shownHash].mode === KEYS[next]);
        $('#visual-save').disabled = !shownHash;
        if (next === mode && $('#visual-name').textContent) return;
        mode = next;
        $('#visual-name').textContent = MODES[mode][0];
        peaks = [];
        blooms = [];
        rings = [];
        paint.clearRect(0, 0, canvas.width, canvas.height);
    }

    /** The visualization for the song now playing. */
    function showSong() {
        shownHash = hashNow();
        picked = false;
        showMode(Math.max(0, KEYS.indexOf(visuals[shownHash]?.mode ?? last)));
    }

    async function keep(hashes, key, saved) {
        for (const hash of hashes) {
            if (key === '') delete visuals[hash];
            else if (saved || !visuals[hash]?.saved) visuals[hash] = {mode: key, saved};
        }
        renderList();
        try {
            visuals = (await send('/visuals', {hashes, mode: key, saved})).visuals;
            void keepShell();
            return true;
        } catch {
            toast('Could not save the visualization. It will be forgotten when the page reloads.', true);
            return false;
        }
    }

    /** Stepping through by hand is noted for the song, once the choice settles. */
    function step(by) {
        picked = true;
        showMode((mode + by + MODES.length) % MODES.length);
        const key = last = KEYS[mode];
        const hash = shownHash;
        store('visual', key);
        clearTimeout(noteTimer);
        if (hash && !visuals[hash]?.saved) noteTimer = setTimeout(() => void keep([hash], key, false), 1500);
    }

    document.addEventListener('playerchange', () => { if (!view.hidden && hashNow() !== shownHash) showSong(); });
    $('#visual-save').addEventListener('click', async () => {
        if (!shownHash) return;
        clearTimeout(noteTimer);
        const on = $('#visual-save').ariaPressed !== 'true';
        const hash = shownHash;
        const key = KEYS[mode];
        // Taking a save back leaves it as the song's last used.
        const done = on ? await keep([hash], key, true) : await keep([hash], '', false) && await keep([hash], key, false);
        showMode(mode);
        if (done) toast(on ? `${MODES[mode][0]} saved for this song.` : 'No longer saved for this song.');
    });

    window.visualLabel = hash => visuals[hash]?.saved ? nameFor(visuals[hash].mode) : undefined;

    /** Chooses ahead of time for songs or whole folders, from the playlist. */
    window.visualMenu = items => {
        const tracks = topmost(items).flatMap(item => isFolder(item) ? tracksUnder(item, subfolders.checked) : [trackAt.get(item)]);
        const hashes = [...new Set(tracks.map(track => track.hash))];
        if (!hashes.length) {
            toast('There are no songs here.', true);
            return;
        }
        const choose = (key, text) => [
            (hashes.every(hash => (visuals[hash]?.saved ? visuals[hash].mode : '') === key) ? '✓ ' : '') + text,
            async () => {
                const many = hashes.length === 1 ? 'this song' : `${hashes.length} songs`;
                if (await keep(hashes, key, key !== '')) toast(`${key ? text : 'No saved visualization'} for ${many}.`);
            }
        ];
        showMenu(...menuAt, [choose('', 'Not saved (last used)'), '-',
            ...KEYS.map(key => choose(key, nameFor(key) + (key === 'hippy' ? ' (needs stems)' : '')))]);
    };

    // Closed to begin with, which leaves the bottom clear for the browser's own full-screen notice.
    function showControls(open) {
        $('#visual-controls').hidden = !open;
        view.classList.toggle('idle', !open);
        $('#visual-hint').hidden = true;
    }

    function showHint() {
        $('#visual-hint').hidden = false;
        clearTimeout(hintTimer);
        hintTimer = setTimeout(() => { $('#visual-hint').hidden = true; }, 4000);
    }

    function openVisualizer() {
        if (movedRecently()) {
            toast('The visualizer stays off for two minutes after you were last moving.', true);
            return;
        }
        $('#mixer').close();
        view.hidden = false;
        showSong();
        showControls(false);
        showHint();
        enterFullScreen();
        void keepAwake();
        window.mixerVisualize(true);
        $('#visual-status').textContent = 'Checking that you’re not moving…';
        startWatching();
    }

    function closeVisualizer(leave = true) {
        if (view.hidden) return;
        view.hidden = true;
        running = false;
        cancelAnimationFrame(frame);
        stopWatching();
        window.mixerVisualize(false);
        if (leave) leaveFullScreen();
        void keepAwake();
    }

    for (const open of document.querySelectorAll('.visual-open')) {
        open.addEventListener('click', () => {
            toggle(moreToggle, more, false);
            openVisualizer();
        });
    }
    $('#visual-close').addEventListener('click', () => closeVisualizer());
    $('#visual-previous').addEventListener('click', () => step(-1));
    $('#visual-next').addEventListener('click', () => step(1));
    view.addEventListener('click', event => {
        if (!event.target.closest('#visual-controls')) showControls($('#visual-controls').hidden);
    });

    // The phone's back gesture or Escape leaves full screen; take the view with it.
    document.addEventListener('fullscreenchange', () => {
        if (document.fullscreenElement || !ownFullScreen) return;
        ownFullScreen = false;
        closeVisualizer();
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape') closeVisualizer();
        if (!view.hidden && event.key === 'ArrowRight') step(1);
        if (!view.hidden && event.key === 'ArrowLeft') step(-1);
    });

    renderList();   // now that saved visualizations can be marked

    // A reload while driving comes back to car mode.
    if (load('car', false) === true) openCar(false);
})();
