# NSP Indexer on Railway

Runs the indexer on [Railway](https://railway.com) with the library in an S3 (or S3-compatible) bucket. Railway builds `railway/Dockerfile`, as `railway.toml` at the repository's root tells it to. The image holds nginx, php-fpm and only the code the indexer needs to run: the two scripts, the page and its assets, `lib/` and the token tool.

## Deploy

1. In Railway, create a service from this GitHub repository. To deploy a branch other than the default one, give its address, for example `https://github.com/<you>/nspindexer/tree/<branch>`.
2. Set the variables below.
3. Under Settings → Networking, generate a domain. The healthcheck (`/health`) comes from `railway.toml`.

Keep the service at one replica. Sessions, the sign-in limit and the cache live inside the container, so a second replica would refuse the sessions the first one gave out.

## Variables

| Variable | |
| --- | --- |
| `STORAGE_NAME` | Required. The bucket's name. |
| `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` | Required. A key that can list and read the bucket. Reading is all the indexer does. |
| `AWS_REGION` | Required. The bucket's region, such as `us-east-1`. |
| `TOKENS_JSON` | The access token records (see below). Without it the indexer starts but serves nothing. |
| `STORAGE_ENDPOINT` | Optional. Only for S3-compatible services: the server's address. |
| `STORAGE_PREFIX` | Optional. Only if the library is in a folder of the bucket. |
| `PHP_MEMORY_LIMIT` | Optional, `1024M` if not set. Reading the title database takes most of it. |

Everything else has a default in the Dockerfile and can be replaced by a variable of the same name.

While a required variable is missing, the deployment still comes up, and every visitor gets an error page ("An error occurred trying to run the app. Contact the administrator.") instead of the library. Which variable it is appears in the Deploy Logs, as a line starting with `nspindexer: cannot run, missing required settings:`.

## Access tokens

Tokens are made with `tools/token.php`, on your own machine. Railway only gets their records, which hold hashes and not the tokens. From a checkout of this repository:

```sh
docker build -f railway/Dockerfile -t nspindexer-railway .
mkdir -p auth
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD/auth:/auth" --entrypoint php \
  nspindexer-railway tools/token.php --file /auth/tokens.json mint "<who it is for>"
tr -d '\n' < auth/tokens.json
```

The token is shown once: keep it. The last command prints the records on one line; paste that as the value of `TOKENS_JSON`. `auth/` is ignored by git.

To add or revoke a token later, run the tool again on the same `auth/tokens.json` (`mint`, `list`, `revoke <id>`, `remove <id>`) paste the new content and deploy the change. A value that is not what the tool writes stops the new deployment from starting, so the one before it stays in service.

## Making it a template

Railway templates are put together in its dashboard (Workspace → Templates → New Template), not in a file. Add one service with this repository as its source, list the variables above with empty values for the person deploying to fill in, and enable public networking over HTTP. No volume and no start command are needed.

## What to expect

- Each deployment or restart ends the sessions (consoles and browsers sign in again with the same token) and empties the cache, so the first listing afterwards downloads the title database again.
- Game files do not pass through Railway: a download is answered with a redirect to a time-limited link to the bucket.
- The sign-in limit (5 attempts a minute per address) uses the client address Railway's proxy reports in `X-Real-IP`.
- Net install is off, because the indexer cannot reach a console at home from Railway. A `prod.keys` file is not set up either.
- Railway's own Storage Buckets are not tested. They are addressed with the bucket's name in the host name, while the indexer puts it in the path when `STORAGE_ENDPOINT` is set.

## Checking the image

```sh
AUTHTEST_TARGET=railway python3 tests/test_auth.py
```

runs the access checks against this image instead of the Apache one.
