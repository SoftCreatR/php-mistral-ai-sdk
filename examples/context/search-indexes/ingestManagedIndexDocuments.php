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

$indexName = MistralAIFactory::env('MISTRAL_INDEX_NAME');
$text = 'PHP is a programming language.';
$response = MistralAIFactory::request(
    'createEmbedding',
    options: ['model' => 'mistral-embed', 'input' => [$text]],
    returnResponse: true,
);

if ($response === null) {
    exit(1);
}

$embedding = \json_decode($response, true, flags: JSON_THROW_ON_ERROR)['data'][0]['embedding'];

// POST /v1/context/search-indexes/{index_name}/documents
MistralAIFactory::request(
    'ingestManagedIndexDocuments',
    [
        'index_name' => $indexName,
    ],
    [
        'documents' => [
            [
                'source_id' => 'sdk-example-document',
                'title' => 'PHP guide',
                'chunks' => [
                    [
                        'locator' => 'char:0-' . \strlen($text),
                        'start_offset' => 0,
                        'end_offset' => \strlen($text),
                        'content' => $text,
                        'content_embedding' => $embedding,
                    ],
                ],
            ],
        ],
    ],
);
