<?php

/*
 * Copyright (c) 2024-present, Sascha Greuel and Contributors
 *
 * Permission to use, copy, modify, and/or distribute this software for any
 * purpose with or without fee is hereby granted, provided that the above
 * copyright notice and this permission notice appear in all copies.
 *
 * THE SOFTWARE IS PROVIDED "AS IS" AND THE AUTHOR DISCLAIMS ALL WARRANTIES
 * WITH REGARD TO THIS SOFTWARE INCLUDING ALL IMPLIED WARRANTIES OF
 * MERCHANTABILITY AND FITNESS. IN NO EVENT SHALL THE AUTHOR BE LIABLE FOR
 * ANY SPECIAL, DIRECT, INDIRECT, OR CONSEQUENTIAL DAMAGES OR ANY DAMAGES
 * WHATSOEVER RESULTING FROM LOSS OF USE, DATA OR PROFITS, WHETHER IN AN
 * ACTION OF CONTRACT, NEGLIGENCE OR OTHER TORTIOUS ACTION, ARISING OUT OF
 * OR IN CONNECTION WITH THE USE OR PERFORMANCE OF THIS SOFTWARE.
 */

require_once \dirname(__DIR__, 2) . '/MistralAIFactory.php';

// POST /v1/workflows/deployments/archives
$path = MistralAIFactory::env('MISTRAL_DEPLOYMENT_ARCHIVE');

if (!\is_file($path) || !\is_readable($path)) {
    throw new RuntimeException('MISTRAL_DEPLOYMENT_ARCHIVE must name a readable .tar.gz file.');
}

$archive = \fopen($path, 'rb');

if ($archive === false) {
    throw new RuntimeException('Could not open the deployment archive.');
}

try {
    $metadata = \fstat($archive);
    $size = $metadata['size'] ?? 0;

    if ($size < 1 || $size > 268435456) {
        throw new RuntimeException('The deployment archive must be nonempty and no larger than 256 MiB.');
    }

    $body = MistralAIFactory::request('createDeploymentArchive', [], ['size' => $size], returnResponse: true);

    if ($body === null) {
        return;
    }

    $upload = \json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    $url = $upload['upload_url'];

    if (\parse_url($url, PHP_URL_SCHEME) !== 'https') {
        throw new RuntimeException('The API did not return an HTTPS upload URL.');
    }

    // Use only the signed upload headers. Do not send the Mistral API key or print the upload URL.
    $client = new \GuzzleHttp\Client(['allow_redirects' => false, 'http_errors' => false, 'timeout' => 60]);

    try {
        $response = $client->put($url, ['headers' => $upload['upload_headers'], 'body' => $archive]);
    } catch (\GuzzleHttp\Exception\GuzzleException) {
        throw new RuntimeException('The archive upload request failed.');
    }

    if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
        throw new RuntimeException('Archive upload failed with HTTP ' . $response->getStatusCode() . '.');
    }

    echo 'Archive ID: ' . $upload['archive_id'] . "\n";
} finally {
    if (\is_resource($archive)) {
        \fclose($archive);
    }
}
