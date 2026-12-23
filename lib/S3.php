<?php

/*
 * A small client for Amazon S3 and S3-compatible object storage. It does the
 * two things the indexer needs: list a bucket, and create time-limited
 * download links, so a console fetches a file straight from the storage
 * while the bucket itself stays private.
 *
 * Requests are signed here (AWS Signature Version 4), so no extra library is
 * needed.
 */
class S3Storage
{
    private $accessKey;
    private $secretKey;
    private $region;
    private $scheme = 'https';
    private $host;
    private $bucketPath = '';
    private $prefix = '';
    private $listing = null;

    /*
     * $endpoint is only for S3-compatible services (MinIO, Backblaze B2,
     * Cloudflare R2, ...): their address, such as "https://minio.lan:9000".
     * $prefix limits the indexer to one folder of the bucket.
     */
    public function __construct($accessKey, $secretKey, $region, $bucket, $endpoint = '', $prefix = '')
    {
        $this->accessKey = $accessKey;
        $this->secretKey = $secretKey;
        $this->region = $region;

        if ($endpoint !== '') {
            $parts = parse_url(preg_match('#^https?://#i', $endpoint) === 1 ? $endpoint : 'https://' . $endpoint);
            if (empty($parts['host'])) {
                throw new RuntimeException("STORAGE_ENDPOINT is not a valid address");
            }
            $this->scheme = strtolower($parts['scheme']);
            $this->host = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
            $this->bucketPath = '/' . $bucket;
        } elseif (strpos($bucket, '.') !== false) {
            // A bucket name with dots does not fit Amazon's certificate as
            // part of the host name, so it goes in the path.
            $this->host = 's3.' . $region . '.amazonaws.com';
            $this->bucketPath = '/' . $bucket;
        } else {
            $this->host = $bucket . '.s3.' . $region . '.amazonaws.com';
        }

        $prefix = trim($prefix, '/');
        if ($prefix !== '') {
            $this->prefix = $prefix . '/';
        }
    }

    /*
     * Every file in the bucket (below the prefix) as path => size in bytes.
     * Asked once per request; a bucket of any size is read page by page.
     */
    public function listFiles()
    {
        if ($this->listing !== null) {
            return $this->listing;
        }
        $files = array();
        $token = null;
        do {
            $query = array('list-type' => '2', 'max-keys' => '1000');
            if ($this->prefix !== '') {
                $query['prefix'] = $this->prefix;
            }
            if ($token !== null) {
                $query['continuation-token'] = $token;
            }
            $page = $this->get($query);
            foreach ($page->Contents as $object) {
                $key = (string)$object->Key;
                if (substr($key, -1) === '/') {
                    continue; // an empty "folder" marker, not a file
                }
                $files[substr($key, strlen($this->prefix))] = (int)(string)$object->Size;
            }
            $token = ((string)$page->IsTruncated === 'true') ? (string)$page->NextContinuationToken : null;
        } while ($token !== null && $token !== '');

        $this->listing = $files;
        return $files;
    }

    /*
     * A link that lets anyone holding it fetch one file for $lifetime
     * seconds. Nothing is sent to the storage to create it. A transfer that
     * is already running is not cut off when the link expires.
     */
    public function downloadUrl($file, $lifetime, $method = 'GET')
    {
        $amzDate = gmdate('Ymd\THis\Z');
        $date = substr($amzDate, 0, 8);
        $scope = $date . '/' . $this->region . '/s3/aws4_request';
        $path = $this->encodePath($this->bucketPath . '/' . $this->prefix . $file);

        // Already in the alphabetical order the signature asks for.
        $query = http_build_query(array(
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => $this->accessKey . '/' . $scope,
            'X-Amz-Date' => $amzDate,
            'X-Amz-Expires' => (string)$lifetime,
            'X-Amz-SignedHeaders' => 'host',
        ), '', '&', PHP_QUERY_RFC3986);

        $request = $method . "\n" . $path . "\n" . $query . "\nhost:" . $this->host . "\n\nhost\nUNSIGNED-PAYLOAD";
        $signature = $this->sign($amzDate, $scope, $request);

        return $this->scheme . '://' . $this->host . $path . '?' . $query . '&X-Amz-Signature=' . $signature;
    }

    // One signed GET on the bucket itself; returns the parsed XML answer.
    private function get(array $query)
    {
        $amzDate = gmdate('Ymd\THis\Z');
        $scope = substr($amzDate, 0, 8) . '/' . $this->region . '/s3/aws4_request';
        $path = $this->bucketPath === '' ? '/' : $this->bucketPath;
        $emptyBody = hash('sha256', '');

        ksort($query);
        $queryString = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $signedHeaders = 'host;x-amz-content-sha256;x-amz-date';
        $request = "GET\n" . $path . "\n" . $queryString . "\n"
            . "host:" . $this->host . "\n"
            . "x-amz-content-sha256:" . $emptyBody . "\n"
            . "x-amz-date:" . $amzDate . "\n"
            . "\n" . $signedHeaders . "\n" . $emptyBody;
        $signature = $this->sign($amzDate, $scope, $request);

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $this->scheme . '://' . $this->host . $path . '?' . $queryString);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'x-amz-content-sha256: ' . $emptyBody,
            'x-amz-date: ' . $amzDate,
            'Authorization: AWS4-HMAC-SHA256 Credential=' . $this->accessKey . '/' . $scope
                . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature,
        ));
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $problem = curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            throw new RuntimeException("the object storage could not be reached: " . $problem);
        }
        $xml = @simplexml_load_string($body);
        if ($status != 200) {
            // The storage's own short reason, such as AccessDenied or
            // NoSuchBucket. Its longer message can repeat the request, so it
            // is left out.
            $code = ($xml !== false && isset($xml->Code)) ? (string)$xml->Code : 'no reason given';
            throw new RuntimeException("the object storage refused the request: HTTP " . $status . ", " . $code);
        }
        if ($xml === false) {
            throw new RuntimeException("the object storage sent an answer that is not a file list");
        }
        return $xml;
    }

    private function sign($amzDate, $scope, $request)
    {
        $key = 'AWS4' . $this->secretKey;
        foreach (explode('/', $scope) as $part) {
            $key = hash_hmac('sha256', $part, $key, true);
        }
        $toSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $request);
        return hash_hmac('sha256', $toSign, $key);
    }

    // Percent-encodes everything except the slashes between folders.
    private function encodePath($path)
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }
}
