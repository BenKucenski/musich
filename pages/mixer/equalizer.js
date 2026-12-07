/*
 * Equalizer, spectrum bars and stem mixer. Loaded after library.js, whose player it listens to.
 *
 * Nothing is routed through Web Audio until the equalizer or stems are switched on, so plain
 * playback is untouched. With stems on, the <audio> element stays the clock (silenced) and the
 * stems play from memory, started together so they stay sample-aligned.
 */
'use strict';

(() => {
    const panel = $('#mixer');
    const stemsAllowed = $('#library').dataset.stems === '1';
    const FREQUENCIES = [60, 170, 310, 600, 1000, 3000, 6000, 12000, 14000, 16000];
    const FLAT = FREQUENCIES.map(() => 0);
    const EQ_PRESETS = {
        'Flat': FLAT,
        'Rock': [5, 4, 3, 1, -1, -1, 1, 3, 4, 4],
        'Pop': [-1, 1, 3, 4, 4, 2, 0, -1, -1, -1],
        'Dance': [6, 5, 2, 0, 0, -3, -4, -4, 0, 0],
        'Jazz': [3, 2, 1, 2, -1, -1, 0, 1, 2, 3],
        'Classical': [0, 0, 0, 0, 0, 0, -3, -3, -3, -5],
        'Bass boost': [7, 6, 5, 3, 1, 0, 0, 0, 0, 0],
        'Treble boost': [0, 0, 0, 0, 0, 2, 4, 6, 7, 7],
        'Voice': [-4, -3, -1, 2, 4, 4, 3, 1, 0, -1]
    };
    const STEM_PRESETS = {
        'Full mix': () => 1,
        'Karaoke (no vocals)': name => name === 'vocals' ? 0 : 1,
        'Vocals only': name => name === 'vocals' ? 1 : 0,
        'No drums': name => name === 'drums' ? 0 : 1,
        'Drums and bass': name => name === 'drums' || name === 'bass' ? 1 : 0,
        'Vocals up': name => name === 'vocals' ? 1.35 : .85
    };

    const settings = {eq: false, stemsOn: false, preamp: 0, bands: [...FLAT], stems: {}, ...load('mixer', {})};
    let saved = JSON.parse($('#presets-data').textContent);
    const remember = () => store('mixer', settings);
    const title = name => name.charAt(0).toUpperCase() + name.slice(1);
    const level = name => settings.stems[name] ?? 1;

    // ---- audio graph -------------------------------------------------
    let context = null;
    let input, preamp, filters, analyser, dry, stemBus;
    let connected = false;
    let buffers = new Map();     // stem name -> AudioBuffer, for loadedHash
    let loadedHash = null;
    let gains = new Map();
    let sources = [];
    let startedAt = 0;
    let startedFrom = 0;
    let visualizing = false;     // the full-screen visualizer is listening
    let scope;                   // detailed analyser for it
    const stemScopes = new Map();

    const mixing = () => stemsAllowed && settings.stemsOn;
    const needStems = () => mixing() || (stemsAllowed && visualizing);
    const wanted = () => settings.eq || mixing() || visualizing;
    const currentHash = () => queue.items[queue.position]?.hash ?? null;
    const usingStems = () => connected && needStems() && buffers.size > 0 && loadedHash === currentHash();

    /** The player is only taken over once the browser lets the context run; until then it plays as normal. */
    function connect() {
        if (!wanted()) return;
        if (!context) {
            context = new (window.AudioContext ?? window.webkitAudioContext)();
            context.addEventListener('statechange', connect);
        }
        if (context.state !== 'running') {
            void context.resume();
            return;
        }
        if (connected) return;
        connected = true;
        preamp = context.createGain();
        filters = FREQUENCIES.map((frequency, i) => {
            const filter = context.createBiquadFilter();
            filter.type = i === 0 ? 'lowshelf' : i === FREQUENCIES.length - 1 ? 'highshelf' : 'peaking';
            filter.frequency.value = frequency;
            filter.Q.value = 1.1;
            return filter;
        });
        analyser = context.createAnalyser();
        analyser.fftSize = 128;
        scope = context.createAnalyser();
        scope.fftSize = 2048;
        analyser.connect(scope);
        input = preamp;
        [preamp, ...filters, analyser, context.destination].reduce((from, to) => from.connect(to) && to);
        dry = context.createGain();
        context.createMediaElementSource(audio).connect(dry).connect(input);
        stemBus = context.createGain();
        stemBus.connect(input);
        apply();
        void loadStems();
    }

    function apply() {
        if (!connected) return;
        preamp.gain.value = settings.eq ? 10 ** (settings.preamp / 20) : 1;
        filters.forEach((filter, i) => { filter.gain.value = settings.eq ? settings.bands[i] : 0; });
        // Stems loaded only for the visualizer are silent; the song itself is what's heard.
        dry.gain.value = usingStems() && mixing() ? 0 : 1;
        stemBus.gain.value = !mixing() || audio.muted ? 0 : audio.volume;
        for (const [name, gain] of gains) gain.gain.value = level(name);
    }

    function stopStems() {
        for (const source of sources) {
            source.stop();
            source.disconnect();
        }
        sources = [];
        gains = new Map();
    }

    function startStems() {
        stopStems();
        apply();
        if (!usingStems() || audio.paused) return;
        startedAt = context.currentTime;
        startedFrom = audio.currentTime;
        for (const [name, buffer] of buffers) {
            if (startedFrom >= buffer.duration) continue;
            const source = context.createBufferSource();
            const gain = context.createGain();
            source.buffer = buffer;
            gain.gain.value = level(name);
            source.connect(gain).connect(stemBus);
            if (!stemScopes.has(name)) {
                const tap = context.createAnalyser();
                tap.fftSize = 2048;
                stemScopes.set(name, tap);
            }
            (mixing() ? gain : source).connect(stemScopes.get(name));
            source.start(0, startedFrom);
            sources.push(source);
            gains.set(name, gain);
        }
    }

    audio.addEventListener('playing', () => { connect(); startStems(); });
    audio.addEventListener('seeked', startStems);
    for (const name of ['pause', 'waiting', 'emptied', 'ended']) audio.addEventListener(name, stopStems);
    audio.addEventListener('volumechange', apply);
    audio.addEventListener('timeupdate', () => {
        if (sources.length && Math.abs(startedFrom + context.currentTime - startedAt - audio.currentTime) > .15) startStems();
    });
    audio.addEventListener('loadedmetadata', () => {
        apply();
        void refreshStems();
        void loadStems();
    });
    for (const type of ['pointerdown', 'keydown']) {
        document.addEventListener(type, () => { if (wanted() && context?.state !== 'running') connect(); });
    }

    // ---- stems -------------------------------------------------------
    const known = new Map();     // hash -> {state, message, stems}
    const working = new Set();
    let loadingHash = null;

    async function request(url, body) {
        const send = () => fetch(url, body && {
            method: 'POST',
            headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': $('meta[name="csrf-token"]').content},
            body: JSON.stringify(body)
        });
        let response = await send();
        if (body && response.status === 403) {
            const page = new DOMParser().parseFromString(await (await fetch('/library')).text(), 'text/html');
            const token = page.querySelector('meta[name="csrf-token"]');
            if (token) {
                $('meta[name="csrf-token"]').content = token.content;
                response = await send();
            }
        }
        const result = await response.json();
        if (!response.ok) throw new Error(result.error ?? 'The request failed.');
        return result;
    }

    function note(hash, state) {
        known.set(hash, state);
        if (state.state === 'working') working.add(hash);
        else working.delete(hash);
        if (hash === currentHash()) {
            renderStems();
            if (state.state === 'done') void loadStems();
        }
    }

    async function refreshStems() {
        const hash = currentHash();
        if (!stemsAllowed || !hash) return;
        try {
            note(hash, await request('/stems?track=' + hash));
        } catch {
            note(hash, {state: 'offline', message: 'Stems need a connection to the server.', stems: []});
        }
    }

    async function step(hash, action) {
        try {
            note(hash, await request('/stems', {action, track: hash}));
        } catch (error) {
            note(hash, {state: 'failed', message: error.message, stems: []});
        }
    }

    // Every separation in progress is moved along, even after the player has gone to another song.
    let polling = false;
    setInterval(async () => {
        if (polling) return;
        polling = true;
        for (const hash of [...working]) await step(hash, 'poll');
        polling = false;
    }, 4000);

    async function loadStems() {
        const hash = currentHash();
        const state = known.get(hash);
        if (!connected || !needStems() || state?.state !== 'done' || loadedHash === hash || loadingHash === hash) return;
        loadingHash = hash;
        stopStems();
        buffers = new Map();     // free the previous song before decoding the next
        loadedHash = null;
        apply();
        renderStems();
        const decoded = new Map();
        try {
            for (const name of state.stems) {
                const response = await fetch(`/stems?track=${hash}&stem=${encodeURIComponent(name)}`);
                if (!response.ok) throw new Error();
                decoded.set(name, await context.decodeAudioData(await response.arrayBuffer()));
                if (hash !== currentHash()) return;
            }
            buffers = decoded;
            loadedHash = hash;
            startStems();
        } catch {
            toast('Could not load the stems for this song.', true);
        } finally {
            if (loadingHash === hash) loadingHash = null;
            renderStems();
        }
    }

    // ---- controls ----------------------------------------------------
    function slider(label, min, max, stepSize, value, change, vertical, show) {
        const range = element('input', {type: 'range', min, max, step: stepSize, ariaLabel: label});
        range.value = value;
        const output = element('output', {textContent: show(value)});
        range.addEventListener('input', () => {
            output.textContent = show(Number(range.value));
            change(Number(range.value));
        });
        if (vertical) range.className = 'vertical';
        return element('label', {className: vertical ? 'band' : 'stem'}, element('span', {textContent: label}), range, output);
    }

    const decibels = value => (value > 0 ? '+' : '') + value;
    const percent = value => `${Math.round(value * 100)}%`;

    function switchEq(on) {
        settings.eq = on;
        $('#eq-on').checked = on;
        connect();
        apply();
        $('#eq-open').ariaPressed = on || settings.stemsOn;
    }

    /** Moving a slider turns the equalizer on. */
    function setBand(change) {
        change();
        if (!settings.eq) switchEq(true);
        apply();
        remember();
        $('#preset').value = '';
    }

    function renderBands() {
        $('#bands').replaceChildren(
            slider('Pre', -12, 12, 1, settings.preamp, value => setBand(() => { settings.preamp = value; }), true, decibels),
            ...FREQUENCIES.map((frequency, i) => slider(frequency < 1000 ? String(frequency) : `${frequency / 1000}k`, -12, 12, 1,
                settings.bands[i], value => setBand(() => { settings.bands[i] = value; }), true, decibels)));
    }

    function dropStems() {
        stopStems();
        buffers = new Map();
        loadedHash = null;
    }

    window.mixerVisualize = on => {
        visualizing = on;
        if (on) {
            connect();
            void refreshStems();
            void loadStems();
        } else if (!mixing()) {
            dropStems();
            apply();
        }
    };
    /** What the visualizer draws from; null until the browser lets audio be analysed. */
    window.mixerTap = () => connected ? {mix: scope, stems: usingStems() ? stemScopes : new Map()} : null;

    function setStemsOn(on) {
        settings.stemsOn = on;
        remember();
        if (on) {
            connect();
            void loadStems();
        } else if (!visualizing) {
            dropStems();
        }
        startStems();
        renderStems();
        $('#eq-open').ariaPressed = on || settings.eq;
    }

    function renderStems() {
        if (!stemsAllowed) return;
        const box = $('#stem-controls');
        const hash = currentHash();
        const state = known.get(hash);
        if (!hash) {
            box.replaceChildren(element('p', {className: 'muted', textContent: 'Play a song to split it into stems.'}));
        } else if (!state) {
            box.replaceChildren(element('p', {className: 'muted', textContent: 'Checking for stems…'}));
        } else if (state.state === 'done') {
            const use = element('input', {type: 'checkbox', checked: settings.stemsOn});
            use.addEventListener('change', () => setStemsOn(use.checked));
            const preset = element('select', {ariaLabel: 'Stem preset'}, new Option('Stem presets…', ''),
                ...Object.keys(STEM_PRESETS).map(name => new Option(name)));
            preset.addEventListener('change', () => {
                if (!preset.value) return;
                for (const name of state.stems) settings.stems[name] = STEM_PRESETS[preset.value](name);
                setStemsOn(true);
            });
            const status = loadingHash === hash ? 'Loading stems…' : '';
            box.replaceChildren(
                element('div', {className: 'mixer-row'}, element('label', {className: 'check'}, use, 'Mix stems'), preset,
                    element('span', {className: 'muted', textContent: status})),
                ...state.stems.map(name => slider(title(name), 0, 1.5, .05, level(name), value => {
                    settings.stems[name] = value;
                    if (!settings.stemsOn) setStemsOn(true);
                    apply();
                    remember();
                }, false, percent)));
        } else if (state.state === 'working') {
            box.replaceChildren(element('p', {role: 'status', textContent: `Splitting… ${state.message}`}),
                element('p', {className: 'muted', textContent: 'You can keep listening. Leave this page open until it finishes.'}));
        } else if (state.state === 'offline') {
            box.replaceChildren(element('p', {className: 'muted', textContent: state.message}));
        } else {
            const split = element('button', {type: 'button', textContent: state.state === 'failed' ? 'Try splitting again' : 'Split this song into stems'});
            split.addEventListener('click', () => {
                note(hash, {state: 'sending', message: '', stems: []});
                void step(hash, 'start');
            });
            if (state.state === 'sending') {
                split.disabled = true;
                split.textContent = 'Sending to StemDeck…';
            }
            box.replaceChildren(split, element('p', {className: 'muted', textContent: state.message}));
        }
    }

    // ---- presets -----------------------------------------------------
    function renderPresets(selected = '') {
        const group = (label, names, prefix) => element('optgroup', {label},
            ...names.map(name => new Option(name, prefix + name)));
        const own = Object.keys(saved);
        $('#preset').replaceChildren(new Option('Custom', ''), group('Common', Object.keys(EQ_PRESETS), 'common:'),
            ...(own.length ? [group('Saved', own, 'saved:')] : []));
        $('#preset').value = selected;
        $('#delete-preset').disabled = !selected.startsWith('saved:');
    }

    $('#preset').addEventListener('change', () => {
        const [kind, ...rest] = $('#preset').value.split(':');
        const name = rest.join(':');
        $('#delete-preset').disabled = kind !== 'saved';
        if (kind === 'common') {
            settings.preamp = 0;
            settings.bands = [...EQ_PRESETS[name]];
        } else if (kind === 'saved') {
            const preset = saved[name];
            settings.preamp = preset.preamp;
            settings.bands = [...preset.bands];
            if (stemsAllowed && Object.keys(preset.stems).length) {
                Object.assign(settings.stems, preset.stems);
                setStemsOn(true);
            }
        } else {
            return;
        }
        switchEq(true);
        remember();
        renderBands();
        renderStems();
    });

    async function changePreset(body, selected) {
        try {
            saved = (await request('/presets', body)).presets;
            renderPresets(selected);
            void keepShell();
        } catch (error) {
            toast(error.message, true);
        }
    }

    $('#save-preset').addEventListener('click', async () => {
        const current = $('#preset').value.startsWith('saved:') ? $('#preset').value.slice(6) : '';
        panel.close();
        const answer = await ask({title: 'Save preset', ok: 'Save', name: current, text: 'Using an existing name replaces it.'});
        openPanel();
        if (!answer?.name) return;
        const preset = {preamp: settings.preamp, bands: settings.bands, stems: settings.stemsOn ? settings.stems : {}};
        await changePreset({action: 'save', name: answer.name, preset}, 'saved:' + answer.name);
    });
    $('#delete-preset').addEventListener('click', () => {
        void changePreset({action: 'delete', name: $('#preset').value.slice(6)}, '');
    });
    $('#eq-on').addEventListener('change', event => {
        switchEq(event.target.checked);
        remember();
    });

    // ---- spectrum ----------------------------------------------------
    const canvas = $('#spectrum');
    let frame = 0;

    function draw() {
        frame = requestAnimationFrame(draw);
        const paint = canvas.getContext('2d');
        paint.clearRect(0, 0, canvas.width, canvas.height);
        if (!connected) return;
        const data = new Uint8Array(analyser.frequencyBinCount);
        analyser.getByteFrequencyData(data);
        const width = canvas.width / 32;
        paint.fillStyle = '#c9bcff';
        for (let i = 0; i < 32; i++) {
            const height = data[i] / 255 * canvas.height;
            paint.fillRect(i * width, canvas.height - height, width - 2, height);
        }
    }

    function openPanel() {
        panel.show();
        cancelAnimationFrame(frame);
        draw();
        renderStems();
        void refreshStems();
    }

    panel.addEventListener('close', () => cancelAnimationFrame(frame));
    $('#eq-open').addEventListener('click', () => panel.open ? panel.close() : openPanel());
    $('#eq-close').addEventListener('click', () => panel.close());
    panel.addEventListener('keydown', event => { if (event.key === 'Escape') panel.close(); });

    $('#eq-on').checked = settings.eq;
    $('#eq-open').ariaPressed = settings.eq || (stemsAllowed && settings.stemsOn);
    $('#stem-section').hidden = !stemsAllowed;
    renderPresets();
    renderBands();
    connect();
})();
