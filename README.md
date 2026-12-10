# musich

Musich is a self-hosted PHP project for private music workflows with Immich. Musich packages MP3s as encrypted PNGs in Immich and keeps their virtual folder structure in a local catalog.

## Start locally

Use PHP 8.4 or later and Composer with access to QuickDRY9. From the repo root in PowerShell:

```powershell
composer install
New-Item -ItemType Directory -Force data | Out-Null
$env:MUSICH_DATA_FOLDER = (Resolve-Path data).Path
php tasks/create_user.php
php -S 127.0.0.1:8080 -t public public/index.php
```

Open `http://127.0.0.1:8080` and sign in with the temporary password. The first sign-in requires a new password. The account command accepts piped lines for email, temporary password, and confirmation. For development with an existing checkout, set `MUSICH_QUICKDRY_SOURCE` to the QuickDRY9 repository root to load its PHP classes directly.

Use `public/` as the document root. Set `MUSICH_DATA_FOLDER` to the same pre-existing absolute directory for CLI and web processes. It defaults to `data/` under the repo. Restrict directory access to musich administrators and its service account, including via ACLs on Windows. The directory holds password hashes, sessions, rate-limit counters, and per-user settings. Immich API keys are stored in the corresponding private JSON files and are readable by anyone with access to those files or their backups. Serve the app over HTTPS outside local development.

## IIS and routing

Point the IIS website at the repository's `public/` directory. Enable the IIS URL Rewrite module and configure PHP FastCGI for the site. The included `public/web.config` serves the stylesheet and library script directly and rewrites page requests to QuickDRY9's front controller, preserving the query string. Set `MUSICH_DATA_FOLDER` for the PHP worker when using a custom path, and give the app pool identity access to that directory.

QuickDRY9 loads page controllers and views from `pages/` and wraps them in `masterpages/layout.php`. The sign-in form is at `/` or `/home`. Account setup and settings use `/change-password` and `/settings`. The sign-out form posts to `/signout`.

## Connect Immich

Create `site.json` in the data folder with your approved server URLs:

```json
{
  "immich_servers": ["https://photos.example.com"]
}
```

Sign in to musich, choose a server, and enter an Immich API key with `user.read` permission. **Test and save** checks the key against the Immich current-user endpoint before storing the connection. Each musich account has its own settings. Prefer HTTPS for Immich so API keys are protected in transit.

## Encrypt an MP3

Install [age](https://github.com/FiloSottile/age) and make it available on `PATH` or set `MUSICH_AGE_BINARY` to its executable path. Generate a dedicated key with `age-keygen -o identity.txt`, save its public recipient in musich, and keep the identity file somewhere private and backed up. The settings page also accepts SSH Ed25519 and RSA public keys supported by age.

```powershell
php tasks/encrypt_mp3.php listener@example.com track.mp3 track.mp3.age
age --decrypt --identity identity.txt --output restored.mp3 track.mp3.age
```

Run the encryption command from a trusted machine with access to the musich data folder. It reads the account's saved public recipient, preserves the original MP3, and requires a new output filename on a filesystem with hard-link support. Keep the matching identity to decrypt the output.

## Import your music

Make `age`, `ffprobe`, and `ffmpeg` available on the CLI's `PATH`. Set the account's public encryption recipient in Settings. For an age identity file, `age-keygen -y identity.txt` prints the public recipient. The importer reads the saved public recipient and leaves the private identity file untouched.

Use an Immich API key with `user.read`, `album.read`, `album.create`, `albumAsset.create`, `asset.upload`, `asset.update`, and `asset.download` permissions. From the repository root:

```powershell
php tasks/import_music.php YOUR_MUSICH_EMAIL C:\web\data\source_music\music --dry-run
php tasks/import_music.php YOUR_MUSICH_EMAIL C:\web\data\source_music\music
```

The dry run counts eligible paths and distinct hashes without contacting Immich. Both modes report and skip MP3s over 32 MB (32,000,000 bytes). An import with only oversized files keeps the existing catalog. The import uploads one PNG per distinct SHA-256 of the complete MP3 bytes to a single owned **Music** album in Immich. Changing ID3 tags changes the hash. Each PNG uses embedded cover art, nearby `cover` / `folder` / `front` artwork, or a placeholder. Its PMI chunks contain the metadata and an age-encrypted copy of the original MP3. Album art, tags, and the content hash are visible to the storage owner.

Musich records each song's source-relative paths in its own JSON catalog. It also writes them into each asset's Immich description (`musich-paths` on the first line, then one path per line), so the Windows player can rebuild the folders from Immich alone; this needs `asset.update` on the key. For music imported before this was added, run `php tasks/tag_paths.php YOUR_MUSICH_EMAIL` once (`--dry-run` only counts). It skips songs whose paths are already written. Multiple paths can point to the same asset.

Each import files the songs that are new to the library into two folders at the top of `/library` (see [Default folders](#default-folders-update-and-reset)) and leaves every other folder as it is. Importing another source folder adds to the same library. The importer leaves the remote assets in Music.

The importer verifies that Immich returns the original PNG byte for byte before marking it complete. Keep the private data folder and import journals with your backup. Temporary Immich failures get up to three automatic retries. This includes a 404 while fetching a newly uploaded original. If a run still stops, rerunning reuses the saved asset ID or the same pending PNG checksum. Source MP3s remain intact.


The [design proposal](documents/immich_music_design_v2.md) provides context for those features. Musich keeps the CLI and web app together in this repository.

## Car mode and visualizer

**Options → 🚗 Car mode** shows the song in large type with big previous, play/pause, and next buttons, and keeps the screen on. A reload comes back to it. The album (or the folder name, if the song has no album tag) and title are sent together as the song title, which is what a car display receives over Bluetooth.

**✨ Visualizer** (under **Options** and in **EQ**) fills the screen (tap to open or close its controls, which include **Exit full screen**): spectrum bars, oscilloscope, tunnel, starburst, starfield, hippy mode, stems, and lava lamps. If the song has been split, the stems drive it. **Hippy mode** needs stems: the vocals grow the flowers, the bass swirls the picture, the drums send out rainbow rings, and the other instruments draw a kaleidoscope. **Lava lamps** gives each stem its own lamp, vocals in the middle (low, middle and high parts of the mix without stems); the louder a part, the hotter its lamp runs, and a hard hit bursts a blob. The visualizer is not for use while driving: while it is open the browser is asked for your location, and moving faster than about 20 mph switches to car mode and keeps the visualizer off for two minutes. If location is denied or unavailable, musich cannot detect movement and only warns you. Location, and keeping the screen on, need HTTPS. Your location stays on the device.

Each song can have its own visualization, shared by all your devices, so a playlist can be left running at an event. Set it ahead of time from a song's or folder's ⋯ menu with **✨ Visualization…** (several selected songs work too), or press **📌 Save** while watching. Songs with a saved one show ✨ before their name. For other songs, stepping through with ‹ › is remembered for that song, and a song never watched uses the last one you picked. A song saved as hippy mode shows the tunnel until its stems are available.

## Default folders, Update and Reset

The library starts with two folders at the top:

- **By Artist and Album:** `Artist / Album / NN Title.mp3`, from the song's tags.
- **Imported:** the folders the songs were in on disk when they were imported.

Folder names match without regard to case, and the first spelling found is kept: if `Gaga` is seen first, songs tagged `GaGa` go into `Gaga`. The same applies when you make or rename folders. A library from before these folders gets them the first time it opens: its folders, with your changes, move into **Imported**, and every song is added to **By Artist and Album**.

**Settings → Library → Update from Musich** adds songs imported since the last update, with the folders recorded for them in Immich, and leaves your own folders and playlists alone. **Reset folders** (tick the box to confirm) deletes every folder and playlist and files all songs into the default folders again. Songs in Immich, saved songs and stems are not affected.

## Organize and play

**Include subfolders**, **Start over**, **Expand all**, **New folder**, offline saving, and **Drag to** are under **Options**. On a phone, 📁 opens the folder tree, and **Options → Full screen** hides the browser bars (not available on iPhone). A reload or visiting Settings leaves full screen.

The Library page is a folder tree beside the open folder's track list, with the player below. Browsing, searching, and organizing keep the music playing.

- **Play:** press a song's play button or double-click it. **Play** and **Shuffle play** start the open folder, and a folder's own play button starts that folder. **Include subfolders** chooses whether the folders below are played too; the playlist then covers the whole open folder, even when you start from a song inside one of them. While the open folder holds the current song, **Play** reads **Pause**, **Resume**, or **Loading…**. A shuffled playlist keeps its order (also after a reload) until you press **Shuffle play** again. **🔁 Loop** in the player (on by default) starts the playlist again when it ends, shuffled or in order; turn it off to stop there.
- **Playlists:** a folder's ⋯ menu → **🎶 Make a playlist**. A playlist (🎶) remembers its own place: the order, the song and the time. Play something else and come back, and **Play** reads **▶ Resume** and picks up there, on any of your devices. **↺ Start over** or **Shuffle play** begins it again, and one that played to its end starts from the top. A playlist always plays the songs in its subfolders too, and keeps its place when renamed or moved. **Playlists** at the top of the page lists them all, with where each was left.
- **Expand:** the ▸ beside a folder shows its contents in the list, and **Expand all** opens every folder below the current one.
- **Select:** click, Ctrl-click, or Shift-click. Use **Copy to…**, **Move to…**, the right-click menu, or drag onto a folder in the tree, list, or path. The **Drag to** setting picks copy or move; hold Ctrl to copy or Shift to move.
- **Folders:** create, rename (F2), copy, move, and remove them. Remove only takes away extra copies and empty folders, so a song never drops out of the library.

These changes apply to the virtual library and survive later imports. After a reload the player carries on from the same song and position, and **▶ Resume** on the folder you were playing picks it up; **↺ Start over** begins again. Browsers often block autoplay until you click the page. To avoid that, allow sound for the site in the browser's site settings.

## Stay signed in and listen offline

Tick **Stay signed in on this device** when signing in. It lasts 90 days unless you choose another length under **Settings → Player**. Signing out or changing the password ends it.

Under **Settings → Player**, choose how long saved songs are kept (30 days by default) and whether every song you play is saved. On the Library page, **Save offline** downloads the selection or the open folder (with **Include subfolders**, everything under it). Saved songs show ⬇ and play without a connection; saving them again restarts their time. Open the library once while connected, then bookmark it or add it to the home screen. Signing out removes the saved songs.

This needs a browser with service workers on the player, such as an Android music player, and HTTPS (or localhost). Players that only take files over USB can't use it. Saved songs are decrypted copies held in the browser, so only turn this on for devices you trust.

## Equalizer and stems

**EQ** in the player bar opens a 10-band equalizer with a preamp, spectrum bars, common presets, and your own saved presets (shared by your devices). Slider positions are remembered per device. Audio is only processed while the equalizer or stems are on.

Stem splitting uses a StemDeck server. Add `"stemdeck_url": "https://stemdeck.example.com"` to `site.json` in the data folder (the same address as BereanFruit's `STEMDECK_URL`), then tick **Settings → Stem splitting → Enable stem splitting**. Play a song, open **EQ**, and choose **Split this song into stems**. Keep the page open while it works. Then set each stem's level or pick a stem preset such as Karaoke.

Splitting sends the decrypted song to the StemDeck server. Stems are stored unencrypted under `stems/` in the data folder and removed after 90 unused days (adjustable). Stems need a connection; they aren't part of offline saving, and decoding them takes a few hundred MB of memory on the playing device.

Playback uses the configured Immich key to fetch the original PNG and decrypt its audio with the Musich data folder's identity.txt. The PHP worker must be able to read that identity and run age. Playback checks MUSICH_AGE_BINARY first, then bin/age.exe (Windows) or bin/age under the private data folder, then the PHP worker's PATH.

## Changing scripts or styles

Raise `JS_VERSION` in `app/bootstrap.php` whenever a script or stylesheet changes, so browsers and installed apps load the new copy.

## Tests

The playlist and resume behavior has tests in `tests/`. They need Node.js 20 or later and no packages:

```powershell
node --test
```
