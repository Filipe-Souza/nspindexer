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
- File Rename Based on TitleID & Version

# Object storage (S3)
The library can live in an Amazon S3 bucket, or in any S3-compatible service, instead of a local directory. Add these to `.env`:

```
AWS_ACCESS_KEY_ID=...
AWS_SECRET_ACCESS_KEY=...
AWS_REGION=us-east-1
STORAGE_NAME=my-bucket
```

`STORAGE_NAME` is the bucket's name, and setting it is what switches object storage on; `GAME_DIR` and `CONTENT_URL` are then ignored. Two more settings are optional: `STORAGE_ENDPOINT` is the address of an S3-compatible server such as MinIO (leave it out for Amazon), and `STORAGE_PREFIX` limits the indexer to one folder of the bucket.

How it works:
- The list of files and their sizes comes from the bucket. File names follow the same rules as on disk.
- Files are downloaded from `index.php/files/<path>`. The indexer answers with a redirect to a link on the storage that is valid for 12 hours, so the file travels straight from the storage to the console and the bucket can stay private. The client has to follow redirects.
- The access key only needs to list the bucket and read its objects (`s3:ListBucket` and `s3:GetObject`).
- Rename and Rom Info are switched off, because they need the file on a local disk.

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
