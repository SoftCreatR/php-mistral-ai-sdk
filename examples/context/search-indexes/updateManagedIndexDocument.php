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

// The index must declare the title field in document_fields.
// PATCH /v1/context/search-indexes/{index_name}/documents/{document_id}
MistralAIFactory::request(
    'updateManagedIndexDocument',
    [
        'index_name' => MistralAIFactory::env('MISTRAL_INDEX_NAME'),
        'document_id' => MistralAIFactory::env('MISTRAL_DOCUMENT_ID'),
    ],
    [
        'title' => 'Updated integration guide',
    ],
);
