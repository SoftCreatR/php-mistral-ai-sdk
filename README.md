# Mistral AI API SDK for PHP

[![Release](https://img.shields.io/github/actions/workflow/status/SoftCreatR/php-mistral-ai-sdk/.github/workflows/create-release.yml?branch=main&label=release)](https://github.com/SoftCreatR/php-mistral-ai-sdk/actions/workflows/create-release.yml)
[![Latest Release](https://img.shields.io/packagist/v/softcreatr/php-mistral-ai-sdk)](https://packagist.org/packages/softcreatr/php-mistral-ai-sdk)
[![PHP](https://img.shields.io/packagist/dependency-v/softcreatr/php-mistral-ai-sdk/php)](composer.json)
[![License](https://img.shields.io/badge/license-ISC-blue.svg)](LICENSE.md)

A lightweight PSR-17/PSR-18 client for the current [Mistral AI API](https://docs.mistral.ai/api), with examples for
every exposed SDK method, SSE streaming, streamed multipart uploads, structured errors, and optional response wrappers.

## Requirements

- PHP 8.2.35+, 8.3.36+, 8.4.27+, 8.5.12+, or 8.6.x. Earlier patch releases in each branch are not supported.
  CI tests PHP 8.2.35 with lowest dependencies and the latest PHP 8.5 release with current dependencies.
  PHP 8.6 is an experimental, non-blocking job.
- A PSR-17 request, stream, and URI factory.
- A PSR-18 HTTP client.
- The JSON extension.

Guzzle is used below because it provides both the PSR-17 factories and a PSR-18 client implementation. The SDK itself depends only on the PSR interfaces, so other compliant implementations remain supported.

## Installation

```bash
composer require softcreatr/php-mistral-ai-sdk guzzlehttp/guzzle
```

## Client Setup

```php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use SoftCreatR\MistralAI\MistralAI;

$factory = new HttpFactory();
$mistral = new MistralAI(
    requestFactory: $factory,
    streamFactory: $factory,
    uriFactory: $factory,
    httpClient: new Client(['stream' => true]),
    apiKey: (string) getenv('MISTRAL_API_KEY'),
);
```

Keep API keys on the server and out of source control.

## Chat Completions

```php
use const JSON_THROW_ON_ERROR;

$response = $mistral->createChatCompletion([
    'model' => 'mistral-small-latest',
    'messages' => [
        ['role' => 'user', 'content' => 'Give me a one-sentence summary of PSR-18.'],
    ],
]);

$result = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
echo $result['choices'][0]['message']['content'];
```

Endpoint methods return a PSR-7 `ResponseInterface`, including calls that deliver SSE events to a callback.

## Responses API

Use [`createResponse()`](examples/responses/createResponse.php) for a new Responses request and
[`countResponseInputTokens()`](examples/responses/countResponseInputTokens.php) to estimate input tokens before sending it.
Pass `stream: true` in the request body for SSE. Keep conversation history in your application: Mistral's current
[Responses API](https://docs.mistral.ai/api/endpoint/responses) does not support server-managed conversations or
background processing.

## Arguments

Body-only endpoints use a single body array:

```php
$mistral->createEmbedding([
    'model' => 'mistral-embed',
    'input' => 'A sentence to embed.',
]);
```

For endpoints with path parameters, a single combined array is the preferred form. Path fields are separated from
the request body using the endpoint template:

```php
$mistral->updateAgent([
    'agent_id' => 'ag_abc123',
    'description' => 'Updated description',
]);
```

Use separate parameter and body arrays when an endpoint needs both query parameters and a request body:

```php
$mistral->updateAgent(
    ['agent_id' => 'ag_abc123'],
    ['description' => 'Updated description'],
);
```

For bodyless endpoints, non-path values become RFC 3986 query parameters. Endpoints that declare a JSON body,
including managed-index document deletion, keep that body separate from path and query parameters. Path parameter
values are URL encoded. The explicit form is available when method names are determined at runtime:

```php
$response = $mistral->request(
    'listFiles',
    ['page' => 0, 'page_size' => 20],
    customHeaders: ['X-Trace-Id' => 'trace_abc123'],
);
```

## Streaming

Set `stream` to `true` and pass a callback. The decoder supports arbitrarily split chunks, CRLF and LF delimiters, comments, multiline data fields, final unterminated frames, and `[DONE]`.

```php
$mistral->createChatCompletion(
    [
        'model' => 'mistral-small-latest',
        'messages' => [['role' => 'user', 'content' => 'Write a short haiku about PHP.']],
        'stream' => true,
    ],
    static function (array $event): void {
        echo $event['choices'][0]['delta']['content'] ?? '';
    },
);
```

An ordinary JSON response is still returned when a callback is supplied without requesting an SSE stream. Inherently streaming endpoints select a `StreamingClientInterface` transport without requiring a body flag.

## File Uploads

Multipart endpoints accept readable local file paths. Files are copied as raw bytes into a temporary stream rather than being base64 encoded or assembled in one large PHP string.

```php
$response = $mistral->uploadFile([
    'file' => __DIR__ . '/batch.jsonl',
    'purpose' => 'batch',
]);
```

Nested non-file values are encoded using bracket notation.

## Errors

4xx and 5xx responses throw `MistralAIException`. The exception keeps the parsed API error, raw response body, response headers, status code, and `x-request-id` for diagnostics.

```php
use SoftCreatR\MistralAI\Exception\MistralAIException;

try {
    $mistral->retrieveModel(['model_id' => 'missing-model']);
} catch (MistralAIException $exception) {
    error_log(sprintf(
        'Mistral AI request %s failed (%d): %s',
        $exception->getRequestId() ?? 'unknown',
        $exception->getCode(),
        $exception->getMessage(),
    ));
}
```

PSR-18 transport failures are wrapped in `MistralAIException` and retain the original exception as `getPrevious()`.

## Response Handling

Response helpers are optional. Endpoint methods still return raw PSR-7 responses; no DTO conversion or payload
validation is applied unless your application requests it.

```php
use SoftCreatR\MistralAI\Response\JsonResponse;
use SoftCreatR\MistralAI\Response\ChatCompletionResponse;

$json = JsonResponse::fromResponse($response);
$data = $json->toArray();
$requestId = $json->getRequestId();

$completion = ChatCompletionResponse::fromJsonResponse($json);
echo $completion->getOutputText();
```

`JsonResponse` snapshots the original body and retains the HTTP response, headers, unknown fields, and raw JSON.
Seekable streams are read without changing their position. Non-seekable streams are consumed, so wrap those
responses before reading them elsewhere. `map()` receives the decoded array; `mapJson()` receives the unchanged
JSON string and preserves JSON distinctions such as objects versus arrays.

`ChatCompletionResponse` exposes `id`, `model`, `choices`, and `usage`. `getOutputText()` reads the first alternative,
accepts string or text-chunk content, and ignores reasoning and unknown chunk types. Pass a choice index to read a
different alternative. `getFinishReason()` exposes the provider's reason without hiding truncation or tool calls.
The DTO checks the common envelope and recognized fields it reads; it is not a complete API-schema validator.
Unknown fields and finish reasons remain available through `toArray()`.

### Optional Validation

[JSONPayloadContract](https://github.com/SoftCreatR/JSONPayloadContract) can validate application-specific JSON
contracts and map results to your own DTOs. It is a suggested dependency, not a runtime requirement of the SDK.
Install it explicitly on PHP 8.3 or newer:

```bash
composer require softcreatr/json-payload-contract:^1.0
php examples/response-handling/withJsonPayloadContract.php
```

The offline example validates the completion's finish reason and the generated JSON before constructing a typed
application DTO. Use Mistral's `response_format` for structured generation, and validate generated values before
using them in your application. SSE callbacks remain plain event arrays; contracts can be applied selectively.

## Examples

Examples load the ignored project-level `.env` through `examples/MistralAIFactory.php`:

```bash
cp .env.example .env
php examples/chat/createChatCompletion.php
```

Administration examples use `MISTRAL_ADMIN_API_KEY`. Resource-specific examples read IDs from the variables
documented in `.env.example`. Fixtures for files, audio, and OCR are under `examples/fixtures`; the optional mapper
uses a local chat-completion fixture without making an API call. Review resource creation, uploads, cancellation,
deletion, role assignment, and authentication examples before running them. Realtime session responses contain
short-lived client secrets and must not be published or logged. The webhook and audio-session examples that
receive credentials do not print them.

For the [deployment archive example](examples/workflows/deployments/createDeploymentArchive.php), point
`MISTRAL_DEPLOYMENT_ARCHIVE` at a local gzipped workflow source archive. The example uploads it to the
API's signed URL and prints only the archive ID.

The non-admin billing methods use the regular `MISTRAL_API_KEY` in the `x-api-key` header rather than as a bearer token.
The managed-index summary generation endpoint returns NDJSON; read the PSR-7 response body directly instead of using
an SSE callback.

Skills use JSON definitions with Markdown bodies loaded from `examples/fixtures/skills/basic-math/SKILL.md`.
The chat quickstart uses `mistral-small-latest`, as in [Mistral's quickstart](https://docs.mistral.ai/inference/quickstarts/send-your-first-request).
The Responses examples use `mistral-large-4`, as in [Mistral's Responses example](https://docs.mistral.ai/inference/watermarking).
Audio examples use [Voxtral 3](https://docs.mistral.ai/studio/audio/migrate-from-voxtral-2). Model availability depends
on your account.

The moderation examples use Mistral Moderation 2. The separate classification examples require an existing
[fine-tuned classifier](https://docs.mistral.ai/resources/deprecated/finetuning/classifier-factory) in `MISTRAL_CLASSIFIER_MODEL_ID`.

To try Search Index ingestion and updates, create an index with an unused name such as `sdk_example`.
Once the index is ready, run [ingestManagedIndexDocuments.php](examples/context/search-indexes/ingestManagedIndexDocuments.php)
and use the returned `results[0].document_id` as `MISTRAL_DOCUMENT_ID` in the update example.

## Supported Methods

The catalog follows the current [Mistral AI API reference](https://docs.mistral.ai/api). Beta endpoints remain grouped by their documented API area, and the v2 Prompts and Skills routes use their endpoint-specific base path automatically.

<!-- ENDPOINT CATALOG START -->

### Chat

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `createChatCompletion` | `POST /v1/chat/completions` | `json` | [PHP](examples/chat/createChatCompletion.php) |

### Responses

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `createResponse` | `POST /v1/responses` | `json` | [PHP](examples/responses/createResponse.php) |
| `countResponseInputTokens` | `POST /v1/responses/input_tokens` | `json` | [PHP](examples/responses/countResponseInputTokens.php) |

### FIM

`codestral-latest` is deprecated and [scheduled to retire on December 31, 2026](https://docs.mistral.ai/models#deprecated--retired-models).
The FIM API reference still uses this model; Mistral does not list a replacement.

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `createFimCompletion` | `POST /v1/fim/completions` | `json` | [PHP](examples/fim/createFimCompletion.php) |

### Embeddings

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `createEmbedding` | `POST /v1/embeddings` | `json` | [PHP](examples/embeddings/createEmbedding.php) |

### Classifiers

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `createModeration` | `POST /v1/moderations` | `json` | [PHP](examples/classifiers/createModeration.php) |
| `createChatModeration` | `POST /v1/chat/moderations` | `json` | [PHP](examples/classifiers/createChatModeration.php) |
| `createClassification` | `POST /v1/classifications` | `json` | [PHP](examples/classifiers/createClassification.php) |
| `createChatClassification` | `POST /v1/chat/classifications` | `json` | [PHP](examples/classifiers/createChatClassification.php) |

### OCR

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `createOcr` | `POST /v1/ocr` | `json` | [PHP](examples/ocr/createOcr.php) |

### Watermark Detection

Use `detectTextWatermark()` for JSON text or `detectFileWatermark()` for a multipart file. Mistral returns
separate verdicts for watermarks and Content Credentials; a missing mark does not establish that content
was human-written. See [Mistral's detection guide](https://docs.mistral.ai/inference/watermarking).

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `detectTextWatermark` | `POST /v1/watermarking/detect` | `json` | [PHP](examples/watermarking/detectTextWatermark.php) |
| `detectFileWatermark` | `POST /v1/watermarking/detect` | `multipart` | [PHP](examples/watermarking/detectFileWatermark.php) |

### Audio

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `listVoices` | `GET /v2/audio/voices` | `none` | [PHP](examples/audio/listVoices.php) |
| `createSpeech` | `POST /v1/audio/speech` | `json` | [PHP](examples/audio/createSpeech.php) |
| `createAudioTranscription` | `POST /v1/audio/transcriptions` | `multipart` | [PHP](examples/audio/createAudioTranscription.php) |
| `createAudioTranscriptionStream` | `POST /v1/audio/transcriptions` | `multipart` | [PHP](examples/audio/createAudioTranscriptionStream.php) |
| `createVoice` | `POST /v1/audio/voices` | `json` | [PHP](examples/audio/createVoice.php) |
| `deleteVoice` | `DELETE /v1/audio/voices/{voice_id}` | `none` | [PHP](examples/audio/deleteVoice.php) |
| `updateVoice` | `PATCH /v1/audio/voices/{voice_id}` | `json` | [PHP](examples/audio/updateVoice.php) |
| `getVoice` | `GET /v1/audio/voices/{voice_id}` | `none` | [PHP](examples/audio/getVoice.php) |
| `getVoiceSampleAudio` | `GET /v1/audio/voices/{voice_id}/sample` | `none` | [PHP](examples/audio/getVoiceSampleAudio.php) |

### Audio / Agents

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `listAudioAgents` | `GET /v1/audio/agents` | `none` | [PHP](examples/audio/agents/listAudioAgents.php) |
| `createAudioAgent` | `POST /v1/audio/agents` | `json` | [PHP](examples/audio/agents/createAudioAgent.php) |
| `retrieveAudioAgent` | `GET /v1/audio/agents/{agent_id}` | `none` | [PHP](examples/audio/agents/retrieveAudioAgent.php) |
| `updateAudioAgent` | `PUT /v1/audio/agents/{agent_id}` | `json` | [PHP](examples/audio/agents/updateAudioAgent.php) |
| `deleteAudioAgent` | `DELETE /v1/audio/agents/{agent_id}` | `none` | [PHP](examples/audio/agents/deleteAudioAgent.php) |
| `listAudioAgentVersions` | `GET /v1/audio/agents/{agent_id}/versions` | `none` | [PHP](examples/audio/agents/listAudioAgentVersions.php) |
| `listAudioAgentSessions` | `GET /v1/audio/agents/{agent_id}/sessions` | `none` | [PHP](examples/audio/agents/listAudioAgentSessions.php) |

### Audio / Sessions

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `createAudioSession` | `POST /v1/audio/sessions` | `json` | [PHP](examples/audio/sessions/createAudioSession.php) |
| `retrieveAudioSession` | `GET /v1/audio/sessions/{session_id}` | `none` | [PHP](examples/audio/sessions/retrieveAudioSession.php) |
| `updateAudioSession` | `PATCH /v1/audio/sessions/{session_id}` | `json` | [PHP](examples/audio/sessions/updateAudioSession.php) |
| `closeAudioSession` | `POST /v1/audio/sessions/{session_id}/close` | `none` | [PHP](examples/audio/sessions/closeAudioSession.php) |
| `deleteAudioSession` (deprecated) | `DELETE /v1/audio/sessions/{session_id}` | `none` | [PHP](examples/audio/sessions/deleteAudioSession.php) |

### Realtime

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `createClientSession` | `POST /v1/client/sessions` | `json` | [PHP](examples/realtime/createClientSession.php) |

### Models

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `listModels` | `GET /v1/models` | `none` | [PHP](examples/models/listModels.php) |
| `retrieveModel` | `GET /v1/models/{model_id}` | `none` | [PHP](examples/models/retrieveModel.php) |
| `deleteModel` | `DELETE /v1/models/{model_id}` | `none` | [PHP](examples/models/deleteModel.php) |
| `updateFineTunedModel` | `PATCH /v1/fine_tuning/models/{model_id}` | `json` | [PHP](examples/models/updateFineTunedModel.php) |
| `archiveModel` | `POST /v1/fine_tuning/models/{model_id}/archive` | `none` | [PHP](examples/models/archiveModel.php) |
| `unarchiveModel` | `DELETE /v1/fine_tuning/models/{model_id}/archive` | `none` | [PHP](examples/models/unarchiveModel.php) |

### Agents

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `createAgent` | `POST /v1/agents` | `json` | [PHP](examples/agents/createAgent.php) |
| `listAgentPages` | `GET /v1/agents/pages` | `none` | [PHP](examples/agents/listAgentPages.php) |
| `retrieveAgent` | `GET /v1/agents/{agent_id}` | `none` | [PHP](examples/agents/retrieveAgent.php) |
| `updateAgent` | `PATCH /v1/agents/{agent_id}` | `json` | [PHP](examples/agents/updateAgent.php) |
| `deleteAgent` | `DELETE /v1/agents/{agent_id}` | `none` | [PHP](examples/agents/deleteAgent.php) |
| `updateAgentVersion` | `PATCH /v1/agents/{agent_id}/version` | `none` | [PHP](examples/agents/updateAgentVersion.php) |
| `listAgentVersions` | `GET /v1/agents/{agent_id}/versions` | `none` | [PHP](examples/agents/listAgentVersions.php) |
| `retrieveAgentVersion` | `GET /v1/agents/{agent_id}/versions/{version}` | `none` | [PHP](examples/agents/retrieveAgentVersion.php) |
| `upsertAgentVersionAlias` | `PUT /v1/agents/{agent_id}/aliases` | `none` | [PHP](examples/agents/upsertAgentVersionAlias.php) |
| `listAgentVersionAliases` | `GET /v1/agents/{agent_id}/aliases` | `none` | [PHP](examples/agents/listAgentVersionAliases.php) |
| `deleteAgentVersionAlias` | `DELETE /v1/agents/{agent_id}/aliases` | `none` | [PHP](examples/agents/deleteAgentVersionAlias.php) |

### Conversations

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `startConversation` | `POST /v1/conversations` | `json` | [PHP](examples/conversations/startConversation.php) |
| `listConversations` | `GET /v1/conversations` | `none` | [PHP](examples/conversations/listConversations.php) |
| `retrieveConversation` | `GET /v1/conversations/{conversation_id}` | `none` | [PHP](examples/conversations/retrieveConversation.php) |
| `deleteConversation` | `DELETE /v1/conversations/{conversation_id}` | `none` | [PHP](examples/conversations/deleteConversation.php) |
| `appendConversation` | `POST /v1/conversations/{conversation_id}` | `json` | [PHP](examples/conversations/appendConversation.php) |
| `listConversationHistory` | `GET /v1/conversations/{conversation_id}/history` | `none` | [PHP](examples/conversations/listConversationHistory.php) |
| `listConversationMessages` | `GET /v1/conversations/{conversation_id}/messages` | `none` | [PHP](examples/conversations/listConversationMessages.php) |
| `restartConversation` | `POST /v1/conversations/{conversation_id}/restart` | `json` | [PHP](examples/conversations/restartConversation.php) |
| `startConversationStream` | `POST /v1/conversations` | `json` | [PHP](examples/conversations/startConversationStream.php) |
| `appendConversationStream` | `POST /v1/conversations/{conversation_id}` | `json` | [PHP](examples/conversations/appendConversationStream.php) |
| `restartConversationStream` | `POST /v1/conversations/{conversation_id}/restart` | `json` | [PHP](examples/conversations/restartConversationStream.php) |

### Files

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `uploadFile` | `POST /v1/files` | `multipart` | [PHP](examples/files/uploadFile.php) |
| `listFiles` | `GET /v1/files` | `none` | [PHP](examples/files/listFiles.php) |
| `retrieveFile` | `GET /v1/files/{file_id}` | `none` | [PHP](examples/files/retrieveFile.php) |
| `deleteFile` | `DELETE /v1/files/{file_id}` | `none` | [PHP](examples/files/deleteFile.php) |
| `downloadFile` | `GET /v1/files/{file_id}/content` | `none` | [PHP](examples/files/downloadFile.php) |
| `retrieveFileSignedUrl` | `GET /v1/files/{file_id}/url` | `none` | [PHP](examples/files/retrieveFileSignedUrl.php) |

### Batch

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `listBatchJobs` | `GET /v1/batch/jobs` | `none` | [PHP](examples/batch/listBatchJobs.php) |
| `createBatchJob` | `POST /v1/batch/jobs` | `json` | [PHP](examples/batch/createBatchJob.php) |
| `retrieveBatchJob` | `GET /v1/batch/jobs/{job_id}` | `none` | [PHP](examples/batch/retrieveBatchJob.php) |
| `deleteBatchJob` | `DELETE /v1/batch/jobs/{job_id}` | `none` | [PHP](examples/batch/deleteBatchJob.php) |
| `cancelBatchJob` | `POST /v1/batch/jobs/{job_id}/cancel` | `none` | [PHP](examples/batch/cancelBatchJob.php) |

### Libraries

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `listLibraries` | `GET /v1/libraries` | `none` | [PHP](examples/libraries/listLibraries.php) |
| `createLibrary` | `POST /v1/libraries` | `json` | [PHP](examples/libraries/createLibrary.php) |
| `retrieveLibrary` | `GET /v1/libraries/{library_id}` | `none` | [PHP](examples/libraries/retrieveLibrary.php) |
| `deleteLibrary` | `DELETE /v1/libraries/{library_id}` | `none` | [PHP](examples/libraries/deleteLibrary.php) |
| `patchLibrary` | `PATCH /v1/libraries/{library_id}` | `json` | [PHP](examples/libraries/patchLibrary.php) |

### Libraries / Documents

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `listLibraryDocuments` | `GET /v1/libraries/{library_id}/documents` | `none` | [PHP](examples/libraries/documents/listLibraryDocuments.php) |
| `uploadLibraryDocument` | `POST /v1/libraries/{library_id}/documents` | `multipart` | [PHP](examples/libraries/documents/uploadLibraryDocument.php) |
| `retrieveLibraryDocument` | `GET /v1/libraries/{library_id}/documents/{document_id}` | `none` | [PHP](examples/libraries/documents/retrieveLibraryDocument.php) |
| `patchLibraryDocument` | `PATCH /v1/libraries/{library_id}/documents/{document_id}` | `json` | [PHP](examples/libraries/documents/patchLibraryDocument.php) |
| `deleteLibraryDocument` | `DELETE /v1/libraries/{library_id}/documents/{document_id}` | `none` | [PHP](examples/libraries/documents/deleteLibraryDocument.php) |
| `retrieveLibraryDocumentTextContent` | `GET /v1/libraries/{library_id}/documents/{document_id}/text_content` | `none` | [PHP](examples/libraries/documents/retrieveLibraryDocumentTextContent.php) |
| `retrieveLibraryDocumentStatus` | `GET /v1/libraries/{library_id}/documents/{document_id}/status` | `none` | [PHP](examples/libraries/documents/retrieveLibraryDocumentStatus.php) |
| `retrieveLibraryDocumentSignedUrl` | `GET /v1/libraries/{library_id}/documents/{document_id}/signed-url` | `none` | [PHP](examples/libraries/documents/retrieveLibraryDocumentSignedUrl.php) |
| `retrieveLibraryDocumentExtractedTextSignedUrl` | `GET /v1/libraries/{library_id}/documents/{document_id}/extracted-text-signed-url` | `none` | [PHP](examples/libraries/documents/retrieveLibraryDocumentExtractedTextSignedUrl.php) |
| `reprocessLibraryDocument` | `POST /v1/libraries/{library_id}/documents/{document_id}/reprocess` | `none` | [PHP](examples/libraries/documents/reprocessLibraryDocument.php) |

### Libraries / Shares

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `listLibraryShares` | `GET /v1/libraries/{library_id}/share` | `none` | [PHP](examples/libraries/shares/listLibraryShares.php) |
| `upsertLibraryShare` | `PUT /v1/libraries/{library_id}/share` | `json` | [PHP](examples/libraries/shares/upsertLibraryShare.php) |
| `deleteLibraryShare` | `DELETE /v1/libraries/{library_id}/share` | `json` | [PHP](examples/libraries/shares/deleteLibraryShare.php) |

### Prompts

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `listPrompts` | `GET /v2/prompts` | `none` | [PHP](examples/prompts/listPrompts.php) |
| `createPrompt` | `POST /v2/prompts` | `json` | [PHP](examples/prompts/createPrompt.php) |
| `retrievePrompt` | `GET /v2/prompts/{prompt_id}` | `none` | [PHP](examples/prompts/retrievePrompt.php) |
| `deletePrompt` | `DELETE /v2/prompts/{prompt_id}` | `none` | [PHP](examples/prompts/deletePrompt.php) |
| `updatePrompt` | `PATCH /v2/prompts/{prompt_id}` | `json` | [PHP](examples/prompts/updatePrompt.php) |
| `listPromptVersions` | `GET /v2/prompts/{prompt_id}/versions` | `none` | [PHP](examples/prompts/listPromptVersions.php) |
| `createPromptVersion` | `POST /v2/prompts/{prompt_id}/versions` | `json` | [PHP](examples/prompts/createPromptVersion.php) |
| `retrievePromptVersion` | `GET /v2/prompts/{prompt_id}/versions/{version}` | `none` | [PHP](examples/prompts/retrievePromptVersion.php) |
| `updatePromptVersionMetadata` | `PATCH /v2/prompts/{prompt_id}/versions/{version}` | `json` | [PHP](examples/prompts/updatePromptVersionMetadata.php) |

### Skills

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `listSkills` | `GET /v2/skills` | `none` | [PHP](examples/skills/listSkills.php) |
| `createSkill` | `POST /v2/skills` | `json` | [PHP](examples/skills/createSkill.php) |
| `retrieveSkill` | `GET /v2/skills/{skill_id}` | `none` | [PHP](examples/skills/retrieveSkill.php) |
| `deleteSkill` | `DELETE /v2/skills/{skill_id}` | `none` | [PHP](examples/skills/deleteSkill.php) |
| `updateSkill` | `PATCH /v2/skills/{skill_id}` | `json` | [PHP](examples/skills/updateSkill.php) |
| `listSkillVersions` | `GET /v2/skills/{skill_id}/versions` | `none` | [PHP](examples/skills/listSkillVersions.php) |
| `createSkillVersion` | `POST /v2/skills/{skill_id}/versions` | `json` | [PHP](examples/skills/createSkillVersion.php) |
| `retrieveSkillVersion` | `GET /v2/skills/{skill_id}/versions/{version}` | `none` | [PHP](examples/skills/retrieveSkillVersion.php) |
| `updateSkillVersionMetadata` | `PATCH /v2/skills/{skill_id}/versions/{version}` | `json` | [PHP](examples/skills/updateSkillVersionMetadata.php) |

### Connectors

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `shareConnectorWithOrganization` | `PUT /v1/connectors/{connector_id}/organization/share` | `none` | [PHP](examples/connectors/shareConnectorWithOrganization.php) |
| `unshareConnectorFromOrganization` | `DELETE /v1/connectors/{connector_id}/organization/share` | `none` | [PHP](examples/connectors/unshareConnectorFromOrganization.php) |
| `createConnectorCredentials` | `POST /v1/connectors/{connector_id_or_name}/{consumer_scope}/credentials` | `json` | [PHP](examples/connectors/createConnectorCredentials.php) |
| `updateConnectorCredentials` | `PATCH /v1/connectors/{connector_id_or_name}/{consumer_scope}/credentials` | `json` | [PHP](examples/connectors/updateConnectorCredentials.php) |
| `deleteConnectorCredentials` | `DELETE /v1/connectors/{connector_id_or_name}/{consumer_scope}/credentials/{credentials_name}` | `none` | [PHP](examples/connectors/deleteConnectorCredentials.php) |
| `createConnector` | `POST /v1/connectors` | `json` | [PHP](examples/connectors/createConnector.php) |
| `listConnectors` | `GET /v1/connectors` | `none` | [PHP](examples/connectors/listConnectors.php) |
| `getConnectorAuthUrl` | `GET /v1/connectors/{connector_id_or_name}/auth_url` | `none` | [PHP](examples/connectors/getConnectorAuthUrl.php) |
| `shareConnector` | `PUT /v1/connectors/{connector_id}/share` | `none` | [PHP](examples/connectors/shareConnector.php) |
| `unshareConnector` | `DELETE /v1/connectors/{connector_id}/share` | `none` | [PHP](examples/connectors/unshareConnector.php) |
| `activateForConsumerConnector` | `POST /v1/connectors/{connector_id}/{consumer_scope}/activate` | `none` | [PHP](examples/connectors/activateForConsumerConnector.php) |
| `deactivateForConsumerConnector` | `POST /v1/connectors/{connector_id}/{consumer_scope}/deactivate` | `none` | [PHP](examples/connectors/deactivateForConsumerConnector.php) |
| `listConnectorTools` | `GET /v1/connectors/{connector_id_or_name}/tools` | `none` | [PHP](examples/connectors/listConnectorTools.php) |
| `getConnectorAuthenticationMethods` | `GET /v1/connectors/{connector_id_or_name}/authentication_methods` | `none` | [PHP](examples/connectors/getConnectorAuthenticationMethods.php) |
| `listConnectorOrganizationCredentials` | `GET /v1/connectors/{connector_id_or_name}/organization/credentials` | `none` | [PHP](examples/connectors/listConnectorOrganizationCredentials.php) |
| `listConnectorWorkspaceCredentials` | `GET /v1/connectors/{connector_id_or_name}/workspace/credentials` | `none` | [PHP](examples/connectors/listConnectorWorkspaceCredentials.php) |
| `listConnectorUserCredentials` | `GET /v1/connectors/{connector_id_or_name}/user/credentials` | `none` | [PHP](examples/connectors/listConnectorUserCredentials.php) |
| `deleteAllConnectorUserCredentials` | `DELETE /v1/connectors/{connector_id_or_name}/user/credentials` | `none` | [PHP](examples/connectors/deleteAllConnectorUserCredentials.php) |
| `retrieveConnector` | `GET /v1/connectors/{connector_id_or_name}` | `none` | [PHP](examples/connectors/retrieveConnector.php) |
| `updateConnector` | `PATCH /v1/connectors/{connector_id}` | `json` | [PHP](examples/connectors/updateConnector.php) |
| `deleteConnector` | `DELETE /v1/connectors/{connector_id}` | `none` | [PHP](examples/connectors/deleteConnector.php) |

### Service Accounts

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `createServiceAccount` | `POST /v1/service-accounts` | `json` | [PHP](examples/service-accounts/createServiceAccount.php) |
| `listServiceAccounts` | `GET /v1/service-accounts` | `none` | [PHP](examples/service-accounts/listServiceAccounts.php) |
| `listAssignableServiceAccountRoles` | `GET /v1/service-accounts/assignable-roles` | `none` | [PHP](examples/service-accounts/listAssignableServiceAccountRoles.php) |
| `retrieveServiceAccount` | `GET /v1/service-accounts/{service_account_id}` | `none` | [PHP](examples/service-accounts/retrieveServiceAccount.php) |
| `updateServiceAccount` | `PATCH /v1/service-accounts/{service_account_id}` | `json` | [PHP](examples/service-accounts/updateServiceAccount.php) |
| `deleteServiceAccount` | `DELETE /v1/service-accounts/{service_account_id}` | `none` | [PHP](examples/service-accounts/deleteServiceAccount.php) |
| `setServiceAccountRoles` | `PUT /v1/service-accounts/{service_account_id}/roles` | `json` | [PHP](examples/service-accounts/setServiceAccountRoles.php) |
| `listServiceAccountRoles` | `GET /v1/service-accounts/{service_account_id}/roles` | `none` | [PHP](examples/service-accounts/listServiceAccountRoles.php) |

### Observability / Scorers

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `listScorers` | `GET /v1/observability/scorers` | `none` | [PHP](examples/observability/scorers/listScorers.php) |
| `createScorer` | `POST /v1/observability/scorers` | `json` | [PHP](examples/observability/scorers/createScorer.php) |
| `retrieveScorer` | `GET /v1/observability/scorers/{scorer_slug}` | `none` | [PHP](examples/observability/scorers/retrieveScorer.php) |
| `updateScorer` | `PATCH /v1/observability/scorers/{scorer_slug}` | `json` | [PHP](examples/observability/scorers/updateScorer.php) |

### Observability / Datasets

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `postDatasetRecordsFromSpans` | `POST /v1/observability/datasets/{dataset_id}/imports/from-spans` | `json` | [PHP](examples/observability/datasets/postDatasetRecordsFromSpans.php) |
| `createDatasetRecords` | `POST /v1/observability/datasets/{dataset_id}/records/bulk` | `json` | [PHP](examples/observability/datasets/createDatasetRecords.php) |
| `createDataset` | `POST /v1/observability/datasets` | `json` | [PHP](examples/observability/datasets/createDataset.php) |
| `getDatasets` | `GET /v1/observability/datasets` | `none` | [PHP](examples/observability/datasets/getDatasets.php) |
| `getDatasetById` | `GET /v1/observability/datasets/{dataset_id}` | `none` | [PHP](examples/observability/datasets/getDatasetById.php) |
| `deleteDataset` | `DELETE /v1/observability/datasets/{dataset_id}` | `none` | [PHP](examples/observability/datasets/deleteDataset.php) |
| `updateDataset` | `PATCH /v1/observability/datasets/{dataset_id}` | `json` | [PHP](examples/observability/datasets/updateDataset.php) |
| `getDatasetRecords` | `GET /v1/observability/datasets/{dataset_id}/records` | `none` | [PHP](examples/observability/datasets/getDatasetRecords.php) |
| `createDatasetRecord` | `POST /v1/observability/datasets/{dataset_id}/records` | `json` | [PHP](examples/observability/datasets/createDatasetRecord.php) |
| `postDatasetRecordsFromFile` | `POST /v1/observability/datasets/{dataset_id}/imports/from-file` | `json` | [PHP](examples/observability/datasets/postDatasetRecordsFromFile.php) |
| `postDatasetRecordsFromPlayground` | `POST /v1/observability/datasets/{dataset_id}/imports/from-playground` | `json` | [PHP](examples/observability/datasets/postDatasetRecordsFromPlayground.php) |
| `postDatasetRecordsFromDataset` | `POST /v1/observability/datasets/{dataset_id}/imports/from-dataset` | `json` | [PHP](examples/observability/datasets/postDatasetRecordsFromDataset.php) |
| `exportDatasetToJsonl` | `GET /v1/observability/datasets/{dataset_id}/exports/to-jsonl` | `none` | [PHP](examples/observability/datasets/exportDatasetToJsonl.php) |
| `getDatasetImportTask` | `GET /v1/observability/datasets/{dataset_id}/tasks/{task_id}` | `none` | [PHP](examples/observability/datasets/getDatasetImportTask.php) |
| `getDatasetImportTasks` | `GET /v1/observability/datasets/{dataset_id}/tasks` | `none` | [PHP](examples/observability/datasets/getDatasetImportTasks.php) |

### Observability / Pipelines

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `createPipeline` | `POST /v1/observability/pipelines` | `json` | [PHP](examples/observability/pipelines/createPipeline.php) |
| `listPipelines` | `GET /v1/observability/pipelines` | `none` | [PHP](examples/observability/pipelines/listPipelines.php) |
| `retrievePipeline` | `GET /v1/observability/pipelines/{pipeline_id}` | `none` | [PHP](examples/observability/pipelines/retrievePipeline.php) |
| `getPipelineResultFields` | `GET /v1/observability/pipelines/{pipeline_id}/results/fields` | `none` | [PHP](examples/observability/pipelines/getPipelineResultFields.php) |
| `updatePipeline` | `PUT /v1/observability/pipelines/{pipeline_id}` | `json` | [PHP](examples/observability/pipelines/updatePipeline.php) |
| `deletePipeline` | `DELETE /v1/observability/pipelines/{pipeline_id}` | `none` | [PHP](examples/observability/pipelines/deletePipeline.php) |

### Observability / Spans

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `aggregateSpanEvaluations` | `POST /v1/observability/spans/evaluations/aggregate` | `json` | [PHP](examples/observability/spans/aggregateSpanEvaluations.php) |
| `searchPipelineResults` | `POST /v1/observability/pipeline-results/search` | `json` | [PHP](examples/observability/spans/searchPipelineResults.php) |
| `searchSpans` | `POST /v1/observability/spans/search` | `json` | [PHP](examples/observability/spans/searchSpans.php) |
| `aggregateSpans` | `POST /v1/observability/spans/aggregate` | `json` | [PHP](examples/observability/spans/aggregateSpans.php) |
| `searchSpanEvaluations` | `POST /v1/observability/spans/evaluations/search` | `json` | [PHP](examples/observability/spans/searchSpanEvaluations.php) |
| `searchLatestSpanEvaluations` | `POST /v1/observability/spans/evaluations/search/latest` | `json` | [PHP](examples/observability/spans/searchLatestSpanEvaluations.php) |
| `getSpanFields` | `GET /v1/observability/spans/fields` | `none` | [PHP](examples/observability/spans/getSpanFields.php) |
| `getSpanEvaluationFields` | `GET /v1/observability/spans/evaluations/fields` | `none` | [PHP](examples/observability/spans/getSpanEvaluationFields.php) |
| `getSpanFieldOptions` | `GET /v1/observability/spans/fields/{field_name}/options` | `none` | [PHP](examples/observability/spans/getSpanFieldOptions.php) |
| `getSpanEvaluationFieldOptions` | `GET /v1/observability/spans/evaluations/fields/{field_name}/options` | `none` | [PHP](examples/observability/spans/getSpanEvaluationFieldOptions.php) |

### Observability / Projects

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `listObservabilityProjects` | `GET /v1/observability/projects` | `none` | [PHP](examples/observability/projects/listObservabilityProjects.php) |
| `retrieveObservabilityProject` | `GET /v1/observability/projects/{project_slug}` | `none` | [PHP](examples/observability/projects/retrieveObservabilityProject.php) |

### Observability / Evaluations

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `listProjectEvaluations` | `GET /v1/observability/projects/{project_slug}/evaluations_v2` | `none` | [PHP](examples/observability/evaluations/listProjectEvaluations.php) |
| `retrieveEvaluation` | `GET /v1/observability/evaluations_v2/{evaluation_slug}` | `none` | [PHP](examples/observability/evaluations/retrieveEvaluation.php) |

### Observability / Evaluations / Runs

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `searchEvaluationRuns` | `POST /v1/observability/evaluations_v2/{evaluation_slug}/runs/search` | `json` | [PHP](examples/observability/evaluations/runs/searchEvaluationRuns.php) |
| `searchAllEvaluationRuns` | `POST /v1/observability/evaluation-runs_v2/search` | `json` | [PHP](examples/observability/evaluations/runs/searchAllEvaluationRuns.php) |
| `retrieveEvaluationRun` | `GET /v1/observability/evaluation-runs_v2/{run_id}` | `none` | [PHP](examples/observability/evaluations/runs/retrieveEvaluationRun.php) |
| `getEvaluationRunStatistics` | `GET /v1/observability/evaluation-runs_v2/{run_id}/statistics` | `none` | [PHP](examples/observability/evaluations/runs/getEvaluationRunStatistics.php) |
| `computeEvaluationRunStatistics` | `POST /v1/observability/evaluation-runs_v2/{run_id}/statistics/compute` | `json` | [PHP](examples/observability/evaluations/runs/computeEvaluationRunStatistics.php) |

### Observability / Evaluations / Records

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `retrieveEvaluationRunRecord` | `GET /v1/observability/evaluation-runs_v2/{run_id}/records/{record_id}` | `none` | [PHP](examples/observability/evaluations/records/retrieveEvaluationRunRecord.php) |
| `searchEvaluationRunRecords` | `POST /v1/observability/evaluation-runs_v2/{run_id}/records/search` | `json` | [PHP](examples/observability/evaluations/records/searchEvaluationRunRecords.php) |

### Observability / Evaluations / Optimizations

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `listOptimizations` | `GET /v1/observability/optimizations` | `none` | [PHP](examples/observability/evaluations/optimizations/listOptimizations.php) |
| `retrieveOptimization` | `GET /v1/observability/optimizations/{optimization_id}` | `none` | [PHP](examples/observability/evaluations/optimizations/retrieveOptimization.php) |
| `listOptimizationTrials` | `GET /v1/observability/optimizations/{optimization_id}/trials` | `none` | [PHP](examples/observability/evaluations/optimizations/listOptimizationTrials.php) |

### Workflows / Deployments

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `unhardenDeployment` | `POST /v1/workflows/deployments/{deployment_id}/unharden` | `none` | [PHP](examples/workflows/deployments/unhardenDeployment.php) |
| `listDeployments` | `GET /v1/workflows/deployments` | `none` | [PHP](examples/workflows/deployments/listDeployments.php) |
| `createDeployment` | `POST /v1/workflows/deployments` | `json` | [PHP](examples/workflows/deployments/createDeployment.php) |
| `updateDeployment` | `PATCH /v1/workflows/deployments/{name}` | `json` | [PHP](examples/workflows/deployments/updateDeployment.php) |
| `deleteDeployment` | `DELETE /v1/workflows/deployments/{name}` | `none` | [PHP](examples/workflows/deployments/deleteDeployment.php) |
| `getDeployment` | `GET /v1/workflows/deployments/{name}` | `none` | [PHP](examples/workflows/deployments/getDeployment.php) |
| `getDeploymentArchive` | `GET /v1/workflows/deployments/{name}/archive` | `none` | [PHP](examples/workflows/deployments/getDeploymentArchive.php) |
| `createDeploymentArchive` | `POST /v1/workflows/deployments/archives` | `json` | [PHP](examples/workflows/deployments/createDeploymentArchive.php) |
| `stopDeployment` | `POST /v1/workflows/deployments/{name}/stop` | `none` | [PHP](examples/workflows/deployments/stopDeployment.php) |
| `startDeployment` | `POST /v1/workflows/deployments/{name}/start` | `none` | [PHP](examples/workflows/deployments/startDeployment.php) |
| `restartDeployment` | `POST /v1/workflows/deployments/{name}/restart` | `none` | [PHP](examples/workflows/deployments/restartDeployment.php) |
| `listDeploymentWorkers` | `GET /v1/workflows/deployments/{name}/workers` | `none` | [PHP](examples/workflows/deployments/listDeploymentWorkers.php) |
| `getDeploymentLogs` | `GET /v1/workflows/deployments/{name}/logs` | `none` | [PHP](examples/workflows/deployments/getDeploymentLogs.php) |
| `streamDeploymentLogs` | `GET /v1/workflows/deployments/{name}/logs/stream` | `none` | [PHP](examples/workflows/deployments/streamDeploymentLogs.php) |

### Context / Search Indexes

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `createManagedIndex` | `POST /v1/context/search-indexes` | `json` | [PHP](examples/context/search-indexes/createManagedIndex.php) |
| `listManagedIndexes` | `GET /v1/context/search-indexes` | `none` | [PHP](examples/context/search-indexes/listManagedIndexes.php) |
| `retrieveManagedIndex` | `GET /v1/context/search-indexes/{index_name}` | `none` | [PHP](examples/context/search-indexes/retrieveManagedIndex.php) |
| `updateManagedIndex` | `PUT /v1/context/search-indexes/{index_name}` | `json` | [PHP](examples/context/search-indexes/updateManagedIndex.php) |
| `deleteManagedIndex` | `DELETE /v1/context/search-indexes/{index_name}` | `none` | [PHP](examples/context/search-indexes/deleteManagedIndex.php) |
| `ingestManagedIndexDocuments` | `POST /v1/context/search-indexes/{index_name}/documents` | `json` | [PHP](examples/context/search-indexes/ingestManagedIndexDocuments.php) |
| `updateManagedIndexDocument` | `PATCH /v1/context/search-indexes/{index_name}/documents/{document_id}` | `json` | [PHP](examples/context/search-indexes/updateManagedIndexDocument.php) |
| `deleteManagedIndexDocuments` | `DELETE /v1/context/search-indexes/{index_name}/documents` | `json` | [PHP](examples/context/search-indexes/deleteManagedIndexDocuments.php) |
| `searchManagedIndex` | `POST /v1/context/search-indexes/{index_name}/search` | `json` | [PHP](examples/context/search-indexes/searchManagedIndex.php) |
| `navigateManagedIndex` | `POST /v1/context/search-indexes/{index_name}/navigate` | `json` | [PHP](examples/context/search-indexes/navigateManagedIndex.php) |
| `readManagedIndex` | `POST /v1/context/search-indexes/{index_name}/read` | `json` | [PHP](examples/context/search-indexes/readManagedIndex.php) |
| `grepManagedIndex` | `POST /v1/context/search-indexes/{index_name}/grep` | `json` | [PHP](examples/context/search-indexes/grepManagedIndex.php) |
| `retrieveManagedIndexChunk` | `GET /v1/context/search-indexes/{index_name}/chunks/{chunk_id}` | `none` | [PHP](examples/context/search-indexes/retrieveManagedIndexChunk.php) |
| `retrieveManagedIndexSummary` | `GET /v1/context/search-indexes/{index_name}/summary_field/{language}` | `none` | [PHP](examples/context/search-indexes/retrieveManagedIndexSummary.php) |
| `generateManagedIndexSummary` | `POST /v1/context/search-indexes/{index_name}/summary_field/{language}` | `none` | [PHP](examples/context/search-indexes/generateManagedIndexSummary.php) |
| `setManagedIndexSummary` | `PUT /v1/context/search-indexes/{index_name}/summary_field/{language}` | `json` | [PHP](examples/context/search-indexes/setManagedIndexSummary.php) |

### Users

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `getWhoAmI` | `GET /v1/whoami` | `none` | [PHP](examples/users/getWhoAmI.php) |
| `getIdentity` | `GET /v1/users/me` | `none` | [PHP](examples/users/getIdentity.php) |
| `listOrganizations` | `GET /v1/users/me/organizations` | `none` | [PHP](examples/users/listOrganizations.php) |
| `listWorkspaces` | `GET /v1/users/me/workspaces` | `none` | [PHP](examples/users/listWorkspaces.php) |

### Observability / Judges

These legacy methods remain for compatibility, but Mistral no longer lists their routes in its published
OpenAPI spec. Use [scorers](https://docs.mistral.ai/studio/observability/online-evaluations/scorers) for new
online evaluations.

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `createJudge` | `POST /v1/observability/judges` | `json` | [PHP](examples/observability/judges/createJudge.php) |
| `getJudges` | `GET /v1/observability/judges` | `none` | [PHP](examples/observability/judges/getJudges.php) |
| `getJudgeById` | `GET /v1/observability/judges/{judge_id}` | `none` | [PHP](examples/observability/judges/getJudgeById.php) |
| `deleteJudge` | `DELETE /v1/observability/judges/{judge_id}` | `none` | [PHP](examples/observability/judges/deleteJudge.php) |
| `updateJudge` | `PUT /v1/observability/judges/{judge_id}` | `json` | [PHP](examples/observability/judges/updateJudge.php) |
| `judgeConversation` | `POST /v1/observability/judges/{judge_id}/live-judging` | `json` | [PHP](examples/observability/judges/judgeConversation.php) |

### Observability / Datasets / Records

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `getDatasetRecord` | `GET /v1/observability/dataset-records/{dataset_record_id}` | `none` | [PHP](examples/observability/datasets/records/getDatasetRecord.php) |
| `deleteDatasetRecord` | `DELETE /v1/observability/dataset-records/{dataset_record_id}` | `none` | [PHP](examples/observability/datasets/records/deleteDatasetRecord.php) |
| `deleteDatasetRecords` | `POST /v1/observability/dataset-records/bulk-delete` | `json` | [PHP](examples/observability/datasets/records/deleteDatasetRecords.php) |
| `judgeDatasetRecord` | `POST /v1/observability/dataset-records/{dataset_record_id}/live-judging` | `json` | [PHP](examples/observability/datasets/records/judgeDatasetRecord.php) |
| `updateDatasetRecordPayload` | `PUT /v1/observability/dataset-records/{dataset_record_id}/payload` | `json` | [PHP](examples/observability/datasets/records/updateDatasetRecordPayload.php) |
| `updateDatasetRecordProperties` | `PUT /v1/observability/dataset-records/{dataset_record_id}/properties` | `json` | [PHP](examples/observability/datasets/records/updateDatasetRecordProperties.php) |

### Observability / Logs

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `searchLogs` | `POST /v1/observability/logs/search` | `json` | [PHP](examples/observability/logs/searchLogs.php) |
| `getLogFields` | `GET /v1/observability/logs/fields` | `none` | [PHP](examples/observability/logs/getLogFields.php) |
| `getLogFieldOptions` | `GET /v1/observability/logs/fields/{field_name}/options` | `none` | [PHP](examples/observability/logs/getLogFieldOptions.php) |

### Observability / Traces

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `searchTraces` | `POST /v1/observability/traces/search` | `json` | [PHP](examples/observability/traces/searchTraces.php) |
| `aggregateTraces` | `POST /v1/observability/traces/aggregate` | `json` | [PHP](examples/observability/traces/aggregateTraces.php) |
| `getTraceFields` | `GET /v1/observability/traces/fields` | `none` | [PHP](examples/observability/traces/getTraceFields.php) |
| `getTraceById` | `GET /v1/observability/traces/{trace_id}` | `none` | [PHP](examples/observability/traces/getTraceById.php) |
| `getTraceSpans` | `GET /v1/observability/traces/{trace_id}/spans` | `none` | [PHP](examples/observability/traces/getTraceSpans.php) |
| `getTraceFieldOptions` | `GET /v1/observability/traces/fields/{field_name}/options` | `none` | [PHP](examples/observability/traces/getTraceFieldOptions.php) |
| `getSpanById` | `GET /v1/observability/traces/{trace_id}/spans/{span_id}` | `none` | [PHP](examples/observability/traces/getSpanById.php) |

### Workflows / Executions

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `getWorkflowExecution` | `GET /v1/workflows/executions/{execution_id}` | `none` | [PHP](examples/workflows/executions/getWorkflowExecution.php) |
| `getWorkflowExecutionHistory` | `GET /v1/workflows/executions/{execution_id}/history` | `none` | [PHP](examples/workflows/executions/getWorkflowExecutionHistory.php) |
| `signalWorkflowExecution` | `POST /v1/workflows/executions/{execution_id}/signals` | `json` | [PHP](examples/workflows/executions/signalWorkflowExecution.php) |
| `queryWorkflowExecution` | `POST /v1/workflows/executions/{execution_id}/queries` | `json` | [PHP](examples/workflows/executions/queryWorkflowExecution.php) |
| `terminateWorkflowExecution` | `POST /v1/workflows/executions/{execution_id}/terminate` | `none` | [PHP](examples/workflows/executions/terminateWorkflowExecution.php) |
| `batchTerminateWorkflowExecutions` | `POST /v1/workflows/executions/terminate` | `json` | [PHP](examples/workflows/executions/batchTerminateWorkflowExecutions.php) |
| `cancelWorkflowExecution` | `POST /v1/workflows/executions/{execution_id}/cancel` | `none` | [PHP](examples/workflows/executions/cancelWorkflowExecution.php) |
| `batchCancelWorkflowExecutions` | `POST /v1/workflows/executions/cancel` | `json` | [PHP](examples/workflows/executions/batchCancelWorkflowExecutions.php) |
| `resetWorkflow` | `POST /v1/workflows/executions/{execution_id}/reset` | `json` | [PHP](examples/workflows/executions/resetWorkflow.php) |
| `updateWorkflowExecution` | `POST /v1/workflows/executions/{execution_id}/updates` | `json` | [PHP](examples/workflows/executions/updateWorkflowExecution.php) |
| `getWorkflowExecutionTraceInfo` | `GET /v1/workflows/executions/{execution_id}/trace/info` | `none` | [PHP](examples/workflows/executions/getWorkflowExecutionTraceInfo.php) |
| `getWorkflowExecutionTraceOtel` | `GET /v1/workflows/executions/{execution_id}/trace/otel` | `none` | [PHP](examples/workflows/executions/getWorkflowExecutionTraceOtel.php) |
| `getWorkflowExecutionTraceSummary` | `GET /v1/workflows/executions/{execution_id}/trace/summary` | `none` | [PHP](examples/workflows/executions/getWorkflowExecutionTraceSummary.php) |
| `getWorkflowExecutionTraceEvents` | `GET /v1/workflows/executions/{execution_id}/trace/events` | `none` | [PHP](examples/workflows/executions/getWorkflowExecutionTraceEvents.php) |
| `streamWorkflowExecution` | `GET /v1/workflows/executions/{execution_id}/stream` | `none` | [PHP](examples/workflows/executions/streamWorkflowExecution.php) |
| `getWorkflowExecutionLogs` | `GET /v1/workflows/executions/{execution_id}/logs` | `none` | [PHP](examples/workflows/executions/getWorkflowExecutionLogs.php) |
| `streamWorkflowExecutionLogs` | `GET /v1/workflows/executions/{execution_id}/logs/stream` | `none` | [PHP](examples/workflows/executions/streamWorkflowExecutionLogs.php) |

### Workflows / Metrics

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `getWorkflowMetrics` | `GET /v1/workflows/{workflow_name}/metrics` | `none` | [PHP](examples/workflows/metrics/getWorkflowMetrics.php) |

### Workflows / Runs

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `listRuns` | `GET /v1/workflows/runs` | `none` | [PHP](examples/workflows/runs/listRuns.php) |
| `getRun` | `GET /v1/workflows/runs/{run_id}` | `none` | [PHP](examples/workflows/runs/getRun.php) |
| `getRunHistory` | `GET /v1/workflows/runs/{run_id}/history` | `none` | [PHP](examples/workflows/runs/getRunHistory.php) |

### Workflows / Schedules

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `getSchedules` | `GET /v1/workflows/schedules` | `none` | [PHP](examples/workflows/schedules/getSchedules.php) |
| `scheduleWorkflow` | `POST /v1/workflows/schedules` | `json` | [PHP](examples/workflows/schedules/scheduleWorkflow.php) |
| `getSchedule` | `GET /v1/workflows/schedules/{schedule_id}` | `none` | [PHP](examples/workflows/schedules/getSchedule.php) |
| `unscheduleWorkflow` | `DELETE /v1/workflows/schedules/{schedule_id}` | `none` | [PHP](examples/workflows/schedules/unscheduleWorkflow.php) |
| `updateSchedule` | `PATCH /v1/workflows/schedules/{schedule_id}` | `json` | [PHP](examples/workflows/schedules/updateSchedule.php) |
| `pauseSchedule` | `POST /v1/workflows/schedules/{schedule_id}/pause` | `json` | [PHP](examples/workflows/schedules/pauseSchedule.php) |
| `resumeSchedule` | `POST /v1/workflows/schedules/{schedule_id}/resume` | `json` | [PHP](examples/workflows/schedules/resumeSchedule.php) |
| `triggerSchedule` | `POST /v1/workflows/schedules/{schedule_id}/trigger` | `json` | [PHP](examples/workflows/schedules/triggerSchedule.php) |

### Workflows / Events

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `getStreamEvents` | `GET /v1/workflows/events/stream` | `none` | [PHP](examples/workflows/events/getStreamEvents.php) |
| `getWorkflowEvents` | `GET /v1/workflows/events/list` | `none` | [PHP](examples/workflows/events/getWorkflowEvents.php) |

### Workflows

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `getWorkflows` | `GET /v1/workflows` | `none` | [PHP](examples/workflows/getWorkflows.php) |
| `getWorkflowRegistrations` | `GET /v1/workflows/registrations` | `none` | [PHP](examples/workflows/getWorkflowRegistrations.php) |
| `executeWorkflow` | `POST /v1/workflows/{workflow_identifier}/execute` | `json` | [PHP](examples/workflows/executeWorkflow.php) |
| `getWorkflow` | `GET /v1/workflows/{workflow_identifier}` | `none` | [PHP](examples/workflows/getWorkflow.php) |
| `updateWorkflow` | `PUT /v1/workflows/{workflow_identifier}` | `json` | [PHP](examples/workflows/updateWorkflow.php) |
| `getWorkflowRegistration` | `GET /v1/workflows/registrations/{workflow_registration_id}` | `none` | [PHP](examples/workflows/getWorkflowRegistration.php) |
| `bulkArchiveWorkflows` | `PUT /v1/workflows/archive` | `json` | [PHP](examples/workflows/bulkArchiveWorkflows.php) |
| `bulkUnarchiveWorkflows` | `PUT /v1/workflows/unarchive` | `json` | [PHP](examples/workflows/bulkUnarchiveWorkflows.php) |
| `archiveWorkflow` | `PUT /v1/workflows/{workflow_identifier}/archive` | `none` | [PHP](examples/workflows/archiveWorkflow.php) |
| `addWorkflowTags` | `POST /v1/workflows/{workflow_identifier}/tags` | `json` | [PHP](examples/workflows/addWorkflowTags.php) |
| `unarchiveWorkflow` | `PUT /v1/workflows/{workflow_identifier}/unarchive` | `none` | [PHP](examples/workflows/unarchiveWorkflow.php) |

### RAG / Ingestion

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `getConfigs` | `GET /v1/rag/ingestion_pipeline_configurations` | `none` | [PHP](examples/rag/ingestion/getConfigs.php) |
| `registerConfig` | `PUT /v1/rag/ingestion_pipeline_configurations` | `json` | [PHP](examples/rag/ingestion/registerConfig.php) |
| `updateRunInfo` | `PUT /v1/rag/ingestion_pipeline_configurations/{id}/run_info` | `json` | [PHP](examples/rag/ingestion/updateRunInfo.php) |

### RAG / Search Indexes

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `getDeploymentSummaries` | `GET /v1/rag/deployments` | `none` | [PHP](examples/rag/search-indexes/getDeploymentSummaries.php) |
| `registerDeployment` | `PUT /v1/rag/deployments` | `json` | [PHP](examples/rag/search-indexes/registerDeployment.php) |
| `unregisterDeployment` | `DELETE /v1/rag/deployments/{deployment_id}` | `none` | [PHP](examples/rag/search-indexes/unregisterDeployment.php) |
| `updateIndexMetrics` | `PUT /v1/rag/deployments/{deployment_id}/metrics` | `json` | [PHP](examples/rag/search-indexes/updateIndexMetrics.php) |

### Triggers

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `createTrigger` | `POST /v1/triggers` | `json` | [PHP](examples/triggers/createTrigger.php) |
| `listTriggers` | `GET /v1/triggers` | `none` | [PHP](examples/triggers/listTriggers.php) |
| `retrieveTrigger` | `GET /v1/triggers/{trigger_id}` | `none` | [PHP](examples/triggers/retrieveTrigger.php) |
| `deleteTrigger` | `DELETE /v1/triggers/{trigger_id}` | `none` | [PHP](examples/triggers/deleteTrigger.php) |
| `listTriggerEvents` | `GET /v1/triggers/{trigger_id}/events` | `none` | [PHP](examples/triggers/listTriggerEvents.php) |

### Webhooks

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `listWebhooks` | `GET /v1/webhooks` | `none` | [PHP](examples/webhooks/listWebhooks.php) |
| `createWebhook` | `POST /v1/webhooks` | `json` | [PHP](examples/webhooks/createWebhook.php) |
| `retrieveWebhook` | `GET /v1/webhooks/{webhook_id}` | `none` | [PHP](examples/webhooks/retrieveWebhook.php) |
| `deleteWebhook` | `DELETE /v1/webhooks/{webhook_id}` | `none` | [PHP](examples/webhooks/deleteWebhook.php) |
| `retrieveWebhookSigningSecret` | `GET /v1/webhooks/{webhook_id}/signing-secret` | `none` | [PHP](examples/webhooks/retrieveWebhookSigningSecret.php) |

### Billing

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `getBudget` | `GET /v1/billing/budget` | `none` | [PHP](examples/billing/getBudget.php) |
| `getSubscription` | `GET /v1/billing/subscription` | `none` | [PHP](examples/billing/getSubscription.php) |

### Administration / Billing

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `queryAdminUsage` | `POST /v1/admin/usage/query` | `json` | [PHP](examples/administration/billing/queryAdminUsage.php) |
| `listAdminRateLimits` | `GET /v1/admin/rate-limit` | `none` | [PHP](examples/administration/billing/listAdminRateLimits.php) |
| `listAdminSpendLimits` | `GET /v1/admin/spend-limit` | `none` | [PHP](examples/administration/billing/listAdminSpendLimits.php) |
| `updateAdminSpendLimits` | `POST /v1/admin/spend-limit` | `json` | [PHP](examples/administration/billing/updateAdminSpendLimits.php) |
| `listAdminUsage` | `GET /v1/admin/usage` | `none` | [PHP](examples/administration/billing/listAdminUsage.php) |

### Administration / Spending Limits

These limits count all usage in their scope, including included usage. They are separate from the monthly
overage cap managed by `listAdminSpendLimits()` and `updateAdminSpendLimits()`.

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `listAdminSpendingLimits` | `GET /v1/admin/spending-limits` | `none` | [PHP](examples/administration/spending-limits/listAdminSpendingLimits.php) |
| `createAdminSpendingLimit` | `POST /v1/admin/spending-limits` | `json` | [PHP](examples/administration/spending-limits/createAdminSpendingLimit.php) |
| `getAppliedAdminSpendingLimits` | `GET /v1/admin/spending-limits/applied` | `none` | [PHP](examples/administration/spending-limits/getAppliedAdminSpendingLimits.php) |
| `deleteAdminSpendingLimit` | `DELETE /v1/admin/spending-limits/{limit_id}` | `none` | [PHP](examples/administration/spending-limits/deleteAdminSpendingLimit.php) |
| `retrieveAdminSpendingLimit` | `GET /v1/admin/spending-limits/{limit_id}` | `none` | [PHP](examples/administration/spending-limits/retrieveAdminSpendingLimit.php) |
| `updateAdminSpendingLimit` | `PATCH /v1/admin/spending-limits/{limit_id}` | `json` | [PHP](examples/administration/spending-limits/updateAdminSpendingLimit.php) |
| `listAdminSpendingLimitApiKeys` | `GET /v1/admin/spending-limits/{limit_id}/api-keys` | `none` | [PHP](examples/administration/spending-limits/listAdminSpendingLimitApiKeys.php) |
| `listAdminSpendingLimitUsers` | `GET /v1/admin/spending-limits/{limit_id}/users` | `none` | [PHP](examples/administration/spending-limits/listAdminSpendingLimitUsers.php) |

### Administration / Users

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `deactivateAdminUser` | `POST /v1/admin/users/{user_id}/deactivate` | `none` | [PHP](examples/administration/users/deactivateAdminUser.php) |
| `reactivateAdminUser` | `POST /v1/admin/users/{user_id}/reactivate` | `none` | [PHP](examples/administration/users/reactivateAdminUser.php) |
| `listAdminUserWorkspaces` | `GET /v1/admin/users/{user_id}/workspaces` | `none` | [PHP](examples/administration/users/listAdminUserWorkspaces.php) |
| `listAdminUsers` | `GET /v1/admin/users` | `none` | [PHP](examples/administration/users/listAdminUsers.php) |
| `createAdminUsers` | `POST /v1/admin/users` | `json` | [PHP](examples/administration/users/createAdminUsers.php) |
| `inviteAdminUsers` | `POST /v1/admin/users-invite` | `json` | [PHP](examples/administration/users/inviteAdminUsers.php) |
| `listAdminInvite` | `GET /v1/admin/users-invite` | `none` | [PHP](examples/administration/users/listAdminInvite.php) |
| `deleteAdminInvite` | `DELETE /v1/admin/users-invite/{invite_uuid}` | `none` | [PHP](examples/administration/users/deleteAdminInvite.php) |
| `updateAdminUser` | `PATCH /v1/admin/users/{user_id}` | `json` | [PHP](examples/administration/users/updateAdminUser.php) |
| `deleteAdminUser` | `DELETE /v1/admin/users/{user_id}` | `none` | [PHP](examples/administration/users/deleteAdminUser.php) |
| `retrieveAdminUser` | `GET /v1/admin/users/{user_id}` | `none` | [PHP](examples/administration/users/retrieveAdminUser.php) |
| `listAdminRoles` | `GET /v1/admin/roles` | `none` | [PHP](examples/administration/users/listAdminRoles.php) |

### Administration / Workspaces

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `listAdminWorkspaces` | `GET /v1/admin/workspaces` | `none` | [PHP](examples/administration/workspaces/listAdminWorkspaces.php) |
| `listAdminWorkspaceUsers` | `GET /v1/admin/workspaces/{workspace_uuid}/users` | `none` | [PHP](examples/administration/workspaces/listAdminWorkspaceUsers.php) |
| `createAdminWorkspace` | `POST /v1/admin/workspaces` | `json` | [PHP](examples/administration/workspaces/createAdminWorkspace.php) |
| `updateAdminWorkspaces` | `PATCH /v1/admin/workspaces/{workspace_uuid}` | `json` | [PHP](examples/administration/workspaces/updateAdminWorkspaces.php) |
| `deleteAdminWorkspaces` | `DELETE /v1/admin/workspaces/{workspace_uuid}` | `none` | [PHP](examples/administration/workspaces/deleteAdminWorkspaces.php) |
| `addAdminUsersWorkspaces` | `POST /v1/admin/workspaces/{workspace_uuid}/add-users` | `json` | [PHP](examples/administration/workspaces/addAdminUsersWorkspaces.php) |
| `addAdminOrUpdateUsersWorkspaces` | `PATCH /v1/admin/workspaces/{workspace_uuid}/users` | `json` | [PHP](examples/administration/workspaces/addAdminOrUpdateUsersWorkspaces.php) |
| `removeAdminUsersWorkspaces` | `DELETE /v1/admin/workspaces/{workspace_uuid}/remove-users` | `json` | [PHP](examples/administration/workspaces/removeAdminUsersWorkspaces.php) |

### Administration / Audit Logs

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `listAdminAuditLogs` | `GET /v1/admin/audit-logs` | `none` | [PHP](examples/administration/audit-logs/listAdminAuditLogs.php) |

### Administration / User Groups

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `listAdminUserGroups` | `GET /v1/admin/user-groups` | `none` | [PHP](examples/administration/user-groups/listAdminUserGroups.php) |
| `createAdminUserGroup` | `POST /v1/admin/user-groups` | `json` | [PHP](examples/administration/user-groups/createAdminUserGroup.php) |
| `retrieveAdminUserGroup` | `GET /v1/admin/user-groups/{group_uuid}` | `none` | [PHP](examples/administration/user-groups/retrieveAdminUserGroup.php) |
| `updateAdminUserGroup` | `PATCH /v1/admin/user-groups/{group_uuid}` | `json` | [PHP](examples/administration/user-groups/updateAdminUserGroup.php) |
| `deleteAdminUserGroup` | `DELETE /v1/admin/user-groups/{group_uuid}` | `none` | [PHP](examples/administration/user-groups/deleteAdminUserGroup.php) |
| `retrieveAdminUserGroupMembers` | `GET /v1/admin/user-groups/{group_uuid}/members` | `none` | [PHP](examples/administration/user-groups/retrieveAdminUserGroupMembers.php) |
| `assignAdminUsersToGroup` | `POST /v1/admin/user-groups/{group_uuid}/members` | `json` | [PHP](examples/administration/user-groups/assignAdminUsersToGroup.php) |
| `removeAdminUsersFromGroup` | `DELETE /v1/admin/user-groups/{group_uuid}/members` | `json` | [PHP](examples/administration/user-groups/removeAdminUsersFromGroup.php) |
| `retrieveAdminGroupWorkspaceAssignments` | `GET /v1/admin/user-groups/{group_uuid}/workspaces` | `none` | [PHP](examples/administration/user-groups/retrieveAdminGroupWorkspaceAssignments.php) |
| `assignAdminGroupToWorkspace` | `POST /v1/admin/user-groups/{group_uuid}/workspaces` | `json` | [PHP](examples/administration/user-groups/assignAdminGroupToWorkspace.php) |
| `updateAdminGroupWorkspaceAssignment` | `PATCH /v1/admin/user-groups/{group_uuid}/workspaces/{workspace_uuid}` | `json` | [PHP](examples/administration/user-groups/updateAdminGroupWorkspaceAssignment.php) |
| `removeAdminGroupFromWorkspace` | `DELETE /v1/admin/user-groups/{group_uuid}/workspaces/{workspace_uuid}` | `none` | [PHP](examples/administration/user-groups/removeAdminGroupFromWorkspace.php) |
| `updateAdminUserGroupOrganizationRole` | `PATCH /v1/admin/user-groups/{group_uuid}/organization-role` | `json` | [PHP](examples/administration/user-groups/updateAdminUserGroupOrganizationRole.php) |

### Administration / API Keys

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `listAdminApiKeys` | `GET /v1/admin/api-keys` | `none` | [PHP](examples/administration/api-keys/listAdminApiKeys.php) |
| `createAdminApiKey` | `POST /v1/admin/api-keys` | `json` | [PHP](examples/administration/api-keys/createAdminApiKey.php) |
| `deleteAdminApiKey` | `DELETE /v1/admin/api-keys/{key_id}` | `none` | [PHP](examples/administration/api-keys/deleteAdminApiKey.php) |

### Administration / SCIM

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `triggerAdminScimSync` | `POST /v1/admin/scim/sync` | `json` | [PHP](examples/administration/scim/triggerAdminScimSync.php) |
| `retrieveAdminScimSyncRun` | `GET /v1/admin/scim/sync/{run_id}` | `none` | [PHP](examples/administration/scim/retrieveAdminScimSyncRun.php) |

### Administration / Vibe Work Analytics

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `usageAdminByUser` | `GET /v1/admin/analytics/vibe/work/usage/by_user_stats` | `none` | [PHP](examples/administration/vibe-work-analytics/usageAdminByUser.php) |
| `usageAdminByAgent` | `GET /v1/admin/analytics/vibe/work/usage/by_agent_stats` | `none` | [PHP](examples/administration/vibe-work-analytics/usageAdminByAgent.php) |
| `usageAdminOverTime` | `GET /v1/admin/analytics/vibe/work/usage/by_time_stats` | `none` | [PHP](examples/administration/vibe-work-analytics/usageAdminOverTime.php) |

### Administration / Vibe Code Analytics

| SDK method | HTTP route | Request body | Example |
| --- | --- | --- | --- |
| `usageAdminByWorkspace` | `GET /v1/admin/analytics/vibe/code/usage/by_workspace` | `none` | [PHP](examples/administration/vibe-code-analytics/usageAdminByWorkspace.php) |
| `usageAdminByOrganization` | `GET /v1/admin/analytics/vibe/code/usage/by_organization` | `none` | [PHP](examples/administration/vibe-code-analytics/usageAdminByOrganization.php) |

<!-- ENDPOINT CATALOG END -->

## Custom API Origin

Pass a hostname or absolute base URL through the constructor's `origin` argument. `basePath` overrides the path
in an absolute origin. Without an override, the SDK selects `/v1` or `/v2` for each endpoint. Examples read
`MISTRAL_API_ORIGIN` and `MISTRAL_API_BASE_PATH` from `.env`.

## Migration Notes

- Use `closeAudioSession()` in new code. It closes the live session without deleting its record.
  `deleteAudioSession()` remains callable in the SDK but is deprecated upstream.
- The legacy judge, Playground dataset import, and RAG deployment registration methods remain for compatibility.
  Their routes are absent from the current OpenAPI spec; do not rely on them for new integrations.
- The `*ManagedIndex*` methods now target `/v1/context/search-indexes`. Method names are unchanged; check the
  [Search Index migration notes](https://docs.mistral.ai/studio/search/search-toolkit/changelog) for upstream changes.
- The nested user-group methods `retrieveAdminNestedGroupsAdmin()` and `setAdminNestedGroupsAdmin()` are removed
  because their routes are no longer documented. The direct group membership and workspace methods remain available.
- The pipeline example now uses `MISTRAL_SCORER_SLUG` instead of `MISTRAL_JUDGE_SLUG`.
- PHP 8.1 is no longer supported. Each supported PHP branch has its own minimum patch version listed above.
- Rename the constructor and URL-builder named argument `apiVersion` to `basePath`, and replace
  `MISTRAL_API_VERSION` with `MISTRAL_API_BASE_PATH`. Leave the latter empty to select versions per endpoint.
  The old `API_VERSION` constant is removed; use `MistralAIURLBuilder::BASE_PATH` for the default path.
- `listVoices()` now uses the cursor-paginated `/v2/audio/voices` route. Use the documented `page_size` and
  `page_token` parameters instead of offset pagination.
- Replace `listAgents()` with `listAgentPages()`, `updateLibrary()` with `patchLibrary()`, and
  `updateLibraryDocument()` with `patchLibraryDocument()`.
- Replace deprecated `createAgentsCompletion()` calls with Conversations operations such as `startConversation()`.
  Adapt the request and response payloads; this is not a drop-in alias.
- Replace the scope-specific connector credential create/update/delete helpers with `createConnectorCredentials()`,
  `updateConnectorCredentials()`, and `deleteConnectorCredentials()`, passing `consumer_scope` as a path parameter.
- Old observability campaign and chat-completion-event operations are removed. Use the current evaluations,
  pipelines, spans, traces, logs, and dataset-import endpoints for new integrations.
- Deprecated direct connector tool calls, workflow-registration execution, and group provisioning helpers are removed.
  Use current workflow execution and group/workspace assignment operations where applicable.

See [CHANGELOG.md](CHANGELOG.md) for the breaking-change summary. Explicit parameter/body pairs remain supported
for query/body separation; private-helper compatibility fallbacks and legacy aliases are not retained.

## Development

```bash
composer update
composer test
composer analyse
vendor/bin/php-cs-fixer fix --dry-run --diff
```

CI also audits dependencies, validates the optional contract example, and requires 100% statement, method,
and element coverage.

## Changelog

See [CHANGELOG.md](CHANGELOG.md) for release history and migration notes.

## License

This library is licensed under the ISC License. See [LICENSE.md](LICENSE.md).
