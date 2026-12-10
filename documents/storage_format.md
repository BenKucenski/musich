# Musich storage format (PMI version 1)

Each song is stored as one ordinary PNG file holding the cover art, the song's metadata and an encrypted copy of the MP3. Anyone can write a player or tool that reads it.

## Layout

A standard PNG with two extra chunks placed just before `IEND`, in this order:

| Chunk | Contents | Encrypted |
| --- | --- | --- |
| `pmMh` | UTF-8 JSON manifest | No |
| `pmAd` | The original MP3 file, encrypted with [age](https://github.com/FiloSottile/age) | Yes |

Both are normal PNG chunks: a 4-byte big-endian data length, the 4-byte type, the data, then a CRC-32 of the type and data.

The cover is at most 640 x 640 when made from artwork. A song without artwork gets a plain 512 x 512 placeholder.

## Manifest

| Field | Meaning |
| --- | --- |
| `format` | `"PMI"` |
| `version` | `1` |
| `codec` | `"mp3"` |
| `sha256` | SHA-256 of the original MP3 |
| `audioBytes` | Size of the original MP3 |
| `title` | Title tag, or the filename without its extension |
| `artist`, `album` | Tag values, or null |
| `durationMs`, `bitRate`, `sampleRate` | Audio properties, or null |
| `tags` | All file-level tags, with lowercase names |
| `encryption` | `{"scheme": "age"}` |
| `payloadSha256` | SHA-256 of the `pmAd` data |

## Reading a song

1. Get the original PNG. Resized copies and thumbnails do not contain the extra chunks.
2. Walk the chunks and read the data of `pmAd`.
3. Decrypt it with your age identity: `age --decrypt --identity identity.txt --output song.mp3 payload.age`
4. Check that the result matches `sha256` in the manifest.

## Limits

- MP3 files up to 32,000,000 bytes.
- Virtual folders are kept in Musich's own catalog, not in the PNG files.
- Without the age identity, the audio cannot be decrypted. Back it up.
