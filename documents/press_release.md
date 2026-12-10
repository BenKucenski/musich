# Use AI to own your stuff: introducing Musich

*The tool is not the issue. The question is who ends up owning what it makes.*

**FOR IMMEDIATE RELEASE, December 2026.** The subscription economy wants you to pay every month and own nothing. AI can help you do the opposite. Musich is proof: a self-hosted music player for streaming the CDs and records you already own.

Ben Kucenski built the proof of concept in about two hours with AI. That was possible because much of the underlying technology was already understood: file storage, encryption and audio playback in a web browser.

The time after that went into quality. None of it went into figuring out how to cut staff and features to increase profits for investors.

There are no ads, no subscription to a catalog and no company deciding what stays in your library.

[Get Musich on GitHub](https://github.com/BenKucenski/musich)

## The ethics of AI: empowerment or gatekeeping

One of the most important ethical tests for AI is what it gets used to do. It can give people more ways to make and own things, so that more products get built. Or it can dig moats: protecting whoever already holds the market, and keeping everyone else out with arbitrary gates.

Three questions separate the two:

- **Who gains a capability?** The person using the product, or only the company selling it?
- **Can you leave?** Do you keep your files and your tools if you stop paying?
- **Are the rules the same for everyone?** Or is AI fine inside a company's platform and forbidden outside it?

A free market depends on people being able to build a better option and others being able to choose it. AI lowers the cost of building that option. Using it to wall the market off wastes the best thing about it.

## Stop renting what you can own

A streaming subscription buys access. Stop paying and the library is gone. Songs can leave the catalog, prices can rise and the app can change, and you get no say.

For years, building your own alternative took more time than most people could spare. AI shrinks that time. Someone who knows what they want and understands the pieces can now build software that serves them, instead of conceding to capitalists who would rather rent it to them forever.

## AI for the company, but not for you

Our view: the corporate line on AI follows the money. AI is welcome when it cuts a payroll or sells a licensed product, and a menace when it competes with the catalog.

- **Tidal** is [banning fully AI-generated music](https://techcrunch.com/2026/11/24/tidal-to-ban-and-remove-millions-of-ai-generated-tracks-as-ai-slop-inundates-music-streaming/) from December 9. Its parent company, Block, [cut more than 4,000 jobs](https://techcrunch.com/2026/02/26/jack-dorsey-block-layoffs-4000-halved-employees-your-company-is-next/) in February, citing AI.
- **Spotify** limits recommendations for [AI personas](https://techcrunch.com/2026/08/11/spotify-will-label-ai-persona-profiles-and-exclude-their-music-from-recommendations/), yet has deals for [AI "fan" covers and remixes](https://www.deseret.com/entertainment/2026/11/11/spotify-to-launch-ai-generated-remixes-and-covers/) of major-label and independent songs. Artists opt in and are paid royalties.

Platforms have good reasons to stop impersonation, infringement and royalty fraud, and asking artists to opt in matters. But stopping those abuses does not require treating AI-generated music itself as illegitimate. The line increasingly looks like whether AI operates inside an established commercial arrangement or outside it.

We see the AI music ban as a smoke screen. It lets a platform look like a defender of human work while the larger economic damage to labor happens behind the scenes. Banning a song does not rehire anyone or raise an artist's pay.

## One CD or 2,500 streams

Selling one $10 CD directly earns a self-released artist about as much as 2,500 Spotify streams. For a 12-song album, that is more than 200 complete listens.

| What the listener does | Artist revenue before costs |
| --- | --- |
| Buys one $10 CD from the artist | $10.00 |
| Streams the artist's songs 2,500 times | About $10.00 |

This assumes $0.004 per stream, an [outside estimate](https://www.chartlex.com/blog/money/how-much-does-spotify-pay-per-stream-2026) of what rights holders receive before any distributor's cut. Spotify does not pay a fixed per-stream rate. A track also needs [1,000 streams in 12 months](https://support.spotify.com/us/artists/article/track-monetization-eligibility/) before it earns any recording royalty from Spotify.

For a small independent artist, those 2,500 streams might not even generate $10. The threshold applies to each track, so 2,500 streams spread evenly over 12 songs is about 208 apiece, and the recording royalties would be zero.

## How Musich works

Kucenski had previously solved the problem of streaming MP3s. The new insight was that music can be stored encrypted inside images. That makes [Immich](https://immich.app), a photo server that is easy to get going, work as the music storage.

1. Rip your CDs, or digitize your records, to MP3.
2. Musich's importer encrypts each song and packs it inside a picture file, with the cover art on the front.
3. Those files are stored in your own Immich server. They look like album covers, and no separate music storage service is needed.
4. Open Musich in a browser. It fetches the original file, not a thumbnail, then decrypts and plays the song.

![The Musich player showing a folder tree, a track list and playback controls](player_screenshot.png)

*The Musich library and player.*

![Songs stored in Immich, each appearing as its album cover](immich_screenshot.webp)

*Songs as they appear in Immich. Plain tiles are songs without cover art.*

Your music stays yours. You upload from your own computer, so you already have the originals, and nothing is destroyed. The player only reads your stored music, by design.

Each picture holds a complete copy of the song, encrypted with [age](https://github.com/FiloSottile/age), an open tool, using a key you create and keep. Cover art and song tags are not encrypted.

The collection can outlive the app. Back up the pictures and your key, and the music, artwork and tags travel together. The [storage format](https://github.com/BenKucenski/musich/blob/main/documents/storage_format.md) is published, so someone could write an entirely different player for the same files.

The player includes:

- Folders, playlists, shuffle and loop
- Offline listening on supported devices
- A 10-band equalizer
- Stem splitting for karaoke and remixing your own listening, with an optional StemDeck server
- A car mode with large controls
- A full-screen visualizer

## Own it

Buy CDs of the music you like. Buy records. Buy them new, and from the artist when you can, because used copies pay the artist nothing.

Then stream it yourself, with an interface that isn't garbage and listening that isn't endlessly interrupted by ads. Use AI to build what you get to keep.

## Installing Musich

Musich is for people comfortable running their own server. There is no music subscription, though you still supply the hardware, power and internet connection. Setup instructions are in the [repository](https://github.com/BenKucenski/musich).

The complete setup can run on a Windows computer:

| Piece | What it does |
| --- | --- |
| [Immich](https://immich.app) (runs in Docker) | Stores the encrypted songs |
| PHP 8.4 or later, Composer and QuickDRY9 | Run the Musich web app |
| [age](https://github.com/FiloSottile/age) | Encrypts and decrypts songs |
| FFmpeg and ffprobe | Read song files during import |
| IIS (or another web server) | Hosts the web app |
| [Cloudflare Tunnel](https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/) (for access away from home) | Provides remote access without directly exposing your web server to the internet |
| StemDeck (optional) | Splits songs into stems |
