# Immich Music Importer and Player

**Technical design — Version 0.2**  
**Status:** Proposed; Immich compatibility and cryptographic implementation require validation.  
**Supersedes:** Version 0.1's hardware-first architecture.

## 1. Executive summary

Two independent GitHub projects enable private playback of a user's existing music collection using their own Immich installation. The importer packages each MP3 into a valid PNG displaying its artwork, preserves metadata, and mirrors the local collection hierarchy. The PHP player indexes the collection, caches artwork and metadata, manages playlists, and retrieves original PNG assets on demand to extract and play audio. Optional public-key encryption protects the embedded MP3. Neither project requires a vendor-operated service, account, catalog, proxy, or telemetry. A dedicated CD-ripping handheld remains a future companion product.

**Your music. Your server. Your player.**

## 2. Architecture and boundaries

```mermaid
flowchart LR
 A[Local MP3 collection] --> B[CLI importer]
 B --> C[Customer Immich server]
 C --> D[Customer PHP player]
 D --> E[Authenticated browser]
 D <--> F[(Local metadata and playlists)]
 D --> G[Clean artwork cache]
 H[GitHub source releases] -. installation only .-> B
 H -. installation only .-> D
```

The developer distributes source code and documentation only. All credentials, media, metadata, playback, and account administration reside on customer-controlled infrastructure. No cross-installation discovery, vendor authentication, remote analytics, public sharing, or vendor-operated audio relay is provided.

## 3. Project A: Immich Music Importer

### 3.1 Command-line interface

Illustrative commands (not implemented):

```sh
immich-music import --source /music --destination Music --server https://photos.example.com --dry-run
immich-music import --source /music --destination Music --server https://photos.example.com --encrypt-to ~/.ssh/id_ed25519.pub
immich-music extract --input track.png --output ./restored --identity ~/.ssh/id_ed25519
```

Prompt for API credentials or read them from a protected configuration or environment variable; avoid command-line secrets and logging. Support recursive scanning, dry runs, progress, retries, resumable jobs, verification, and machine-readable reports. Never delete or modify source MP3s. Reject paths escaping the source root and do not follow symlinks by default.

### 3.2 Collection hierarchy

Example local tree:

```text
Music/
  Rock/Fleetwood Mac/Rumours/01 - Second Hand News.mp3
  Rock/Fleetwood Mac/Rumours/02 - Dreams.mp3
  Classical/Beethoven/Symphony 9/01.mp3
```

Create the logical destination root if absent and reproduce relative subdirectories. **Immich albums are not necessarily nested filesystem folders.** The importer must not assume an upload API can create arbitrary physical directories. Use a provider adapter with two proposed modes:

- API mode: create or reuse albums named by complete relative path (e.g. `Music/Rock/Fleetwood Mac/Rumours`); store the canonical relative path in each manifest. The player reconstructs the folder tree, including the root. Empty directories may require a separate catalog manifest.
- External-library mode: optionally write actual nested directories to a customer-configured filesystem share or mounted external library, then request or await an Immich scan. This requires separate filesystem permissions and is not achievable with an API key alone.

Verify current Immich API capabilities before choosing any native folder mapping. Never write directly into Immich-managed internal upload directories.

### 3.3 Metadata and artwork

Read ID3v1/v2 and supported embedded frames using a maintained parser. Preserve original MP3 bytes including tags; normalize title, artist, album artist, album, track/disc number and totals, year/date, genre, composer, duration, bitrate, sample rate, comments, lyrics, identifiers, replay gain, and available artwork. Preserve additional supported frames in a versioned representation; report unsupported frames rather than promising lossless normalized extraction of every possible tag. Use embedded front cover first, then local folder artwork, then a generated neutral placeholder. External metadata lookup is optional and off by default. Validate image size and type.

### 3.4 Import algorithm

1. Validate source, destination, server and credentials; enumerate MP3s.
2. Read tags, artwork, source-relative path and SHA-256; calculate stable import identity.
3. Resolve or create destination collection; package one PNG per track.
4. Optionally encrypt MP3 bytes before packaging; do not encrypt visible artwork or manifest by default.
5. Upload original PNG, associate with destination album, verify successful retrieval and checksum, record mapping locally.
6. Resume interrupted runs; skip verified identical imports; report changed files and conflicts. Never delete remote assets automatically. Handle partial upload/album association failures separately.

Use content hashes and relative paths for idempotency; encrypted output may differ each run because of randomized encryption, so do not rely solely on PNG hashes. Keep an importer journal; document privacy implications of plaintext hashes. Limit parallelism and temporary disk use.

## 4. Shared Portable Music Image (PMI) format

One PNG per song is the default, replacing the earlier one-PNG-per-album proposal. This permits a full original-file download per selected song without transferring an entire album. An album is a logical grouping of tracks.

Use standard PNG signature, IHDR, image data and IEND; insert private ancillary chunks before IEND. Proposed chunk names: `pmMh` (UTF-8 JSON manifest), `pmAd` (audio payload, plaintext or encrypted). The lowercase first and second letters designate ancillary/private chunks; uppercase third letter respects the reserved bit. The lowercase fourth letter indicates safe-to-copy under PNG editing rules, not guaranteed preservation. For large payloads define bounded, ordered segments in a future format revision. Validate CRC, chunk lengths, PNG signature, manifest schema and cryptographic integrity. Never execute embedded content.

```json
{
  "format": "PMI", "version": 1,
  "relativePath": "Rock/Artist/Album/01.mp3",
  "title": "Example Song", "artist": "Example Artist",
  "album": "Example Album", "track": 1,
  "durationMs": 240000, "codec": "mp3",
  "audioBytes": 9600000,
  "encryption": {"scheme": "none"}
}
```

The final schema also specifies payload digest, segment ordering, metadata limits, original filename, artwork type and optional recipient fingerprint. Store SHA-256 of stored payload for verification; plaintext hashes are optional for encrypted media because they can reveal known-content matches. Keep original MP3 intact for extraction. Publish format specification, sample files with original/public-domain audio, and interoperability tests. Do not rely on thumbnails or re-encoded images to preserve audio. Metadata and artwork remain visible to storage administrators even when audio is encrypted.

## 5. Optional SSH-key-based encryption

Use a vetted hybrid encryption implementation such as age with supported SSH public keys (RSA or Ed25519, subject to implementation compatibility). The importer accepts a public key; the corresponding private key is required to decrypt. Do not encrypt bulk MP3 bytes directly with RSA, use SSH login as encryption, invent cryptography, or require the private key for import. Use authenticated encryption and randomized per-file keys through the library/tool. Prefer a dedicated encryption identity rather than reusing a server login key. Hardware-backed SSH keys and agents may not support decryption; test supported formats and passphrase handling. Document key backup and irreversible loss if no private key or recovery recipient remains. Optionally support multiple recipients.

Encrypted payloads must be authenticated before releasing audio; for MVP, decrypt and verify the entire selected track into bounded temporary storage. No plaintext audio at rest beyond transient processing. Never log keys or passphrases. The player should distinguish missing key, wrong key, corrupted file and unsupported format without exposing secrets.

## 6. Project B: Self-hosted PHP Music Player

### 6.1 Deployment and account administration

PHP application with a web UI, CLI administration, database (SQLite for single-instance MVP; optional MySQL), and private artwork cache. Deploy behind HTTPS using a customer-managed web server or Docker. Require authentication for all library, artwork and playback endpoints. No public signup or vendor account. CLI examples:

```sh
php bin/console user:create alice
php bin/console user:reset-password alice
php bin/console user:disable alice
php bin/console library:sync alice
```

Prompt for passwords; use PHP password_hash/password_verify with Argon2id where available, secure sessions, CSRF protection, login rate limits and session invalidation. Provide migrations, backups and least-privilege filesystem permissions. Disable accounts without silently deleting playlists.

### 6.2 User setup

Each authenticated user supplies their Immich base URL, least-privilege read API key, and selected root collections. Test connection and show available albums/logical folders. Store credentials encrypted at rest with an installation secret outside the web root; never expose them to browsers. Selection is a player-side scope, not necessarily an Immich API permission boundary. Recommend a dedicated Immich account with only intended assets where practical. Verify API key permission capabilities. Each user may supply a private decryption identity in account settings if needed.

Default key handling: unlock a passphrase-protected identity for the current session; do not persist the passphrase. Optional persistent private-key storage must be explicitly enabled, encrypted at rest, access-controlled, removable, and documented as trusting the self-hosted PHP administrator. Prefer a dedicated identity; do not require a user's SSH login private key. Avoid passing secrets in shell arguments; use a vetted library or isolated subprocess with safe argument handling and protected input. A compromised server can access keys while unlocked; this is not end-to-end encryption against the player host.

### 6.3 Indexing and artwork cache

Sync selected Immich collections and identify PMI assets. Retrieve original PNGs as necessary to parse manifests; if byte ranges are supported, optionally read only the manifest. Store normalized metadata, asset ID, relative folder path, payload properties, encryption status and sync state. Extract or re-encode visible artwork into an ordinary clean image containing no audio chunks or unneeded metadata. Validate output and cache privately; deduplicate artwork by clean-image hash within an appropriate authorization boundary. Never retain original PNGs or MP3s in the persistent player cache. Initial indexing may require downloading all originals if range access is unavailable. Background jobs or CLI sync update changed assets and mark missing assets without destroying playlists. Keep per-user library isolation and enforce access on every request.

### 6.4 Database model

| Entity | Key fields |
|---|---|
| users | id, username, password_hash, status |
| connections | user_id, base_url, encrypted_api_key |
| roots | connection_id, collection_id, logical_path |
| tracks | id, connection_id, asset_id, relative_path, metadata_json, duration, encryption, artwork_id, sync_status |
| artwork | id, owner_scope, clean_hash, private_path |
| playlists | id, user_id, name, timestamps |
| playlist_items | id, playlist_id, track_id, sort_order |
| identities | user_id, fingerprint, encrypted_key_reference, policy |
| sync_jobs | connection_id, cursor, status, error_summary |

Use foreign keys, transactions and authorization checks. Track IDs are stable within a connection; playlist items are references, not audio copies. Allow repeated tracks if desired; each occurrence has its own item ID. Missing tracks remain identifiable until user removes or relinks them.

### 6.5 Library and playlists

Browse folder tree, albums, artists, songs and playlists; search cached metadata. Select a folder and play its tracks in track-number or filename order, with optional recursive playback, shuffle, repeat and queue. Show encryption/availability state. Drag-and-drop supports:

- **Copy:** add a reference to the target playlist; leave source intact.
- **Move:** add to target and remove source playlist item atomically; never move the actual Immich asset.
- **Reorder:** change item position within a playlist.
- Drag from the library always copies a reference. Provide explicit Copy/Move controls and keyboard alternatives; default to Copy to avoid accidental removal. Multiple playlists can reference the same track. No cross-user playlist sharing or public song links in MVP.

### 6.6 Playback pipeline

```mermaid
sequenceDiagram
 participant B as Browser
 participant P as PHP player
 participant I as Immich
 B->>P: Authenticated request for track ID
 P->>P: Authorize user and resolve asset
 P->>I: Download original PNG using API key
 I-->>P: Complete original PNG
 P->>P: Validate, extract, decrypt if required
 P-->>B: audio/mpeg response
```

Retrieve the full original asset from Immich for each selected track (not a thumbnail). For MVP, spool into bounded private temporary storage, validate and extract MP3, decrypt if needed, then serve with correct MIME type and content length. Delete temporary files on completion, failure, timeout and scheduled cleanup. This is on-demand delivery, not necessarily immediate progressive playback; startup latency depends on file size and network. Implement browser seeking via authenticated HTTP range responses over the extracted temporary track, with short-lived session-bound reuse if needed; otherwise document limited seeking. Do not persist audio as a library cache. Future optimization: stream unencrypted chunks progressively or use upstream ranges where supported. Never release unauthenticated encrypted plaintext. Browser playback uses standard HTML audio and Media Session where supported.

## 7. Security and privacy

- Restrict outbound Immich connections to administrator-approved hosts; prevent SSRF, DNS rebinding and unsafe redirects. Private LAN hosts may be explicitly allowed by the administrator; deny arbitrary loopback, metadata endpoints and other internal services. Validate TLS and do not forward credentials across redirects.
- Treat tags, manifests, artwork and paths as untrusted; escape HTML, use parameterized SQL, enforce size/time limits, prevent path traversal and isolate image processing.
- Use secure cookies, CSRF defenses, per-user authorization, rate limits and bounded concurrency. Prevent cache URLs from bypassing authentication. No secrets or audio in logs, analytics or crash reports.
- No vendor telemetry, account service, audio proxy or centralized catalog. GitHub distribution is independent of playback. Customer PHP server does process audio and credentials; do not claim otherwise.
- Document local backups, credential rotation, identity deletion, retention and temporary-file cleanup. Use restrictive permissions and encrypted disks where appropriate.

## 8. Copyright and legal risk minimization (US-focused)

The project distributes general-purpose software for private playback and archival interoperability, not access to music. RIAA, labels and publishers are more directly relevant to music than the MPA (film). No architecture prevents a lawsuit. Open source and encryption do not immunize developers or users.

Design requirements: no vendor-hosted audio, no cross-user or cross-installation music discovery, no public sharing or download exchange, no DRM circumvention, no bundled unlicensed music/artwork, no infringement-oriented marketing. Encryption is for confidentiality on user-controlled storage, not evasion of copyright enforcement. Support ordinary audio import/export and document the open container transparently. Users must have rights to copy and access media; ownership of a CD is not blanket permission to reproduce or distribute it. Future CD ripping limited to unprotected audio CDs; obtain legal review before shipping.

Relevant legal principles include Sony v. Universal, 464 U.S. 417 (1984), substantial noninfringing uses, and MGM v. Grokster, 545 U.S. 913 (2005), inducement liability. See 17 U.S.C. §§ 106, 107, 512 and 1201 for exclusive rights, fair use, conditional safe harbors and anti-circumvention. These are starting points, not a complete or current legal opinion. Do not assume DMCA agent registration creates immunity; counsel should determine whether any safe harbor applies to actual operations. Maintain a copyright contact and appropriate policies; review license obligations, entity structure and insurance with counsel. No current case-law research was performed for this revision.

Suggested README positioning: “Open-source tools for organizing and privately playing audio you are authorized to copy and access, using storage you control.”

## 9. Performance and storage

At 320 kbps, a four-minute track is approximately 9.6 MB plus artwork and container overhead; 10,000 such tracks require about 96 GB plus artwork. Per-track artwork duplication increases Immich storage; player-side clean artwork deduplication reduces local cache size. At one hour/day, 320 kbps audio is about 4.32 GB/month per listener before overhead. The customer bears Immich-to-player and player-to-browser bandwidth. No developer-operated streaming bandwidth. Benchmark indexing, concurrent playback, encryption overhead and temporary disk usage; set configurable limits.

## 10. Implementation roadmap

1. Publish shared PMI specification and test fixtures; implement round-trip packaging and extraction, then optional age encryption.
2. Validate Immich original-byte preservation, upload limits, album APIs, permissions, range behavior and external-library workflows against supported versions.
3. Implement CLI importer with hierarchy mapping, metadata extraction, journal, retries and verification.
4. Implement PHP authentication, connection setup, sync and clean artwork cache.
5. Implement full-file playback, decryption, queue, folder playback and seeking.
6. Implement playlists, drag-and-drop Copy/Move, accessibility and multi-user isolation.
7. Publish independent GitHub repositories, installation guides, security policy, chosen open-source licenses and reproducible tests. License choice remains open; permissive licensing is a candidate, subject to dependency compatibility.
8. Consider desktop CD ripping and handheld hardware only after software validation.

## 11. Acceptance tests

| Area | Pass condition |
|---|---|
| Round trip | Extracted MP3 is byte-identical to original |
| Hierarchy | Nested local paths reconstructed in player; root created or reused |
| Idempotency | Reimport does not create duplicate logical tracks |
| Metadata | Common tags and artwork preserved; unsupported tags reported |
| Immich | Original downloaded PNG retains payload and checksum |
| Encryption | Correct identity decrypts; wrong key and tampering fail safely |
| Artwork | Cached image contains no audio payload and displays normally |
| Playback | Full original fetched on demand; audio plays; temp files removed |
| Playlists | Copy preserves source; Move removes source reference only; reorder persists |
| Isolation | One user cannot access another user's tracks, keys, artwork or playlists |
| Failure | Network interruption, malformed files and oversized payloads fail safely |
| Privacy | Network trace shows no vendor-operated endpoint receiving user data |

## 12. Open decisions and blockers

- Confirm Immich version-specific album/folder and external-library capabilities; API-only physical nested folders are not assumed.
- Validate original asset byte preservation and range support; full-track retrieval is baseline.
- Choose importer language, PHP framework, database deployment and compatible cryptographic dependency.
- Decide whether persistent private-key storage is needed; session unlock is safer default.
- Choose open-source licenses and dependency policy. Obtain targeted copyright legal review before commercial launch.
- Define exact PMI schema, bounds and encrypted envelope interoperability before freezing version 1.

## 13. Future companion hardware (retained from version 0.1)

Optional embedded Linux handheld using a Raspberry Pi Zero 2 W-class board, USB host for external optical drive, microSD, display, physical controls, DAC/headphone amplifier, battery and charging circuitry. Use libcdio/cdparanoia, LAME, optional FLAC, MusicBrainz and local playback. Support offline operation and direct import/sync to the customer's Immich server. USB optical-drive power, standby consumption, safe shutdown, enclosure and certification require validation. Earlier rough prototype component estimate was $65–$130, not a supplier quote. No hardware dependency for either software project. Future storage adapters may include WebDAV, filesystem, S3/MinIO and conventional audio libraries.
