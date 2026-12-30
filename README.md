# NSP Indexer
> PHP Indexer for Switch NSP (XCI NSZ XCZ) by proconsule and jangrewe

![Preview](docs/preview.jpg)

# How To
Place all files into a directory on your webserver, then copy `config.defaults.php` to `config.php` and adjust it to your needs.

Your filenames need to contain at least a Title ID in the format `[0100XXXXXXXXYYYY]`, and Updates also need a version tag like `[v1441792]`.

Hope you enjoy it!

# Features
- List NSP, XCI, NSZ and XCZ titles in a fancy way (Base Games, DLCs and Updates)
- Check For latest Update version of game file (if any)
- Compatible with tinfoil Custom Index JSON (if called with `index.php/?tinfoil`)
- Compatible with DBI plaintext list (if called with `index.php/?DBI`)
- Net Install (if TCP port 2000 of Switch is reachable by webserver)
- NSP Internal TitleID Check
- XCI Internal TitleID Check (if keys supplied)
- NSP & XCI File Decryption
- File Rename Based on TitleID & Version (not available while access tokens are in use, see below)

# Access tokens
Nothing about the library is given out without an access token: not the list of games, not the artwork, not the files. Only three things answer without one: the empty page that asks for the token, `?auth`, where a token is traded for a session, and `?health`, which says the server is up and nothing else.

There is one kind of token and it only reads. A token looks like `nsp_<16 hex digits>_<43 characters>`; the first part is the key id that names it in lists and logs, the second is the secret.

**Making a token.** Set `TOKENS_FILE` in `.env` to a path outside the web root, then:

```
php tools/token.php mint "Switch in the living room"   # prints the token, once
php tools/token.php list                               # ids, labels, state: never the secrets
php tools/token.php revoke <id> [reason]               # stops working on the next request
php tools/token.php remove <id>
```

With the Docker setup, where the tokens live in `./auth` and the server only reads them: `docker compose run --rm -v "$PWD/auth:/tokens" apache php tools/token.php --file /tokens/tokens.json mint "<label>"`. The tool can also be run anywhere else with `--file <path>` and the resulting file put in place (as a Kubernetes Secret, for example). The file holds a salted PBKDF2-HMAC-SHA3-512 hash of each secret (200,000 rounds), so reading the file does not let anyone sign in. Until the file has at least one token that is not revoked, every request is answered with `503`.

**Using a token.**
- Web page: it asks for the token before it loads anything. The session is held in the page's memory only, so a refresh asks again.
- A client: `POST index.php?auth` with `{"token": "nsp_..."}` answers `{"session": "...", "expires": <unix time>}`. Send `Authorization: Bearer <session>` with every other request. A session lasts 12 hours and ends early when the token is revoked or the server's cache directory is cleared (a container restart, for one). A `401` means: sign in again.
- NX Shelf (the Switch installer): enter the token under Options, or put `token=nsp_...` in its settings file.
- Tinfoil and DBI cannot sign in this way, so their lists (`?tinfoil`, `?DBI`) only answer to clients that send a session.

**What else changed with it.**
- Files are handed out by the application, at `index.php/files/<path>`, which is where access is checked. `GAME_DIR`, `CACHE_DIR` and `TOKENS_FILE` therefore have to be outside the web root: the indexer refuses to run otherwise, because the web server would give their contents to anyone. `CONTENT_URL` is no longer used.
- The bundled web server configuration (see `Dockerfile`) serves only `index.php`, `netinstall.php` and the page's own `css`, `js` and `img`. If you run your own web server, do the same; in particular `.env` must not be downloadable.
- A browser download and Net Install use a link signed for one file and a limited time (`?link=<path>` returns one), because neither can send the session.
- Rename is switched off: it changes the library, and tokens only read. `ENABLE_RENAME` is no longer used.
- Signing in is limited to 5 attempts a minute from one address and 30 a minute in total. Every refusal reads `Invalid token.`, whether the token is malformed, unknown, wrong or revoked.
- Sessions are signed with a key kept in `CACHE_DIR`, so several instances have to share that directory, or each will only accept its own sessions.
- A token travels in the clear over plain HTTP. Put the indexer behind HTTPS if the network is not yours alone.

`python3 tests/test_auth.py` runs the checks for all of this against the real server in Docker.

# Object storage (S3)
The library can live in an Amazon S3 bucket, or in any S3-compatible service, instead of a local directory. Add these to `.env`:

```
AWS_ACCESS_KEY_ID=...
AWS_SECRET_ACCESS_KEY=...
AWS_REGION=us-east-1
STORAGE_NAME=my-bucket
```

`STORAGE_NAME` is the bucket's name, and setting it is what switches object storage on; `GAME_DIR` is then ignored. Two more settings are optional: `STORAGE_ENDPOINT` is the address of an S3-compatible server such as MinIO (leave it out for Amazon), and `STORAGE_PREFIX` limits the indexer to one folder of the bucket.

How it works:
- The list of files and their sizes comes from the bucket. File names follow the same rules as on disk.
- Files are downloaded from `index.php/files/<path>`, with a session as for everything else. The indexer answers with a redirect to a link on the storage that is valid for 12 hours, so the file travels straight from the storage to the console and the bucket can stay private. The client has to follow redirects.
- The access key only needs to list the bucket and read its objects (`s3:ListBucket` and `s3:GetObject`).
- Rename and Rom Info are switched off, because they need the file on a local disk.

# Missing settings

If a setting the indexer cannot run without is missing (the library's place, the bucket's keys when `STORAGE_NAME` is set, `TOKENS_FILE`, `CACHE_DIR`, `ALLOWED_EXTENSIONS` or one of the `REGEX_` settings), every request is answered with an error: the page shows "An error occurred trying to run the app. Contact the administrator.", and consoles get the same words as JSON. Which settings are missing is written to the server's log, in a line starting with `nspindexer: cannot run, missing required settings:`. The settings can be in `.env` or in the environment.

# Railway

`railway.toml` and the `railway/` folder deploy the indexer on [Railway](https://railway.com) from this repository, with the library in a bucket. See [railway/README.md](railway/README.md).

# Known Issue
- 32Bit System suffer for >2GB limit in many way (fseek and so on) so some features are not working like Rom Info. for Windows users use php > 7.0 as also on 64bit machines lower versions have 32bit integers.

# FAQ
**Question:** I am a 32bit system and rom info button doesn't show, why?

**Answer** Rom info button is disabled on 32bit system. sorry but with php on a 32bit system is impossible to do decryption

**Q:** What is the differnces between master and dev branch?

**A:** Master branch is stable and updated only when all features are tested and stable. Dev branch often have more features but may (mostly with proconsule commits) have bugs.

**Q:** I found a bug, where i can report that?

**A:** Here on github as usual, or on GBAtemp forum here https://gbatemp.net/threads/nsp-indexer.591541/

# Thanks to
- SciresM for aes128.py we ported to PHP for NCA decryption
- duckbill007 for support on DBI Installer
- blawar for nsp update version look suggestion and all tinfoil cool stuff
- Ejec at GBAtemp forum (for his bugs reports)
