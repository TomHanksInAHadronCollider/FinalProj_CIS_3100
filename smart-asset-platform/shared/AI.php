<?php
declare(strict_types=1);

use Google\Cloud\AIPlatform\V1\Blob;
use Google\Cloud\AIPlatform\V1\Client\PredictionServiceClient;
use Google\Cloud\AIPlatform\V1\Content;
use Google\Cloud\AIPlatform\V1\GenerateContentRequest;
use Google\Cloud\AIPlatform\V1\GenerationConfig;
use Google\Cloud\AIPlatform\V1\Part;
use Google\Cloud\AIPlatform\V1\PredictRequest;
use Google\Cloud\AIPlatform\V1\Schema;
use Google\Cloud\AIPlatform\V1\Type;
use Google\Protobuf\ListValue;
use Google\Protobuf\Struct;
use Google\Protobuf\Value;

/** Rate limit / outage: safe to retry later. */
final class TransientAIError extends RuntimeException {}

/** Bad input, blocked content, misconfiguration: retrying will not help. */
final class PermanentAIError extends RuntimeException {}

interface AIProvider
{
    /** Run Gemini on the file; returns the decoded JSON object. */
    public function analyze(array $task, string $bytes, string $mime, string $filename, string $kind): array;
    /** 768-d text embedding. */
    public function embedText(string $text, bool $isQuery = false): array;
    /** 1408-d multimodal embedding of an image, or null if the format isn't supported. */
    public function embedImage(string $bytes, string $mime): ?array;
    /** 1408-d multimodal embedding of short text (same space as images). */
    public function embedMultimodalText(string $text): array;
    public function modelVersion(): string;
}

final class AI
{
    public const TEXT_DIM = 768;
    public const MM_DIM = 1408;

    private static ?AIProvider $instance = null;

    public static function get(): AIProvider
    {
        if (self::$instance === null) {
            self::$instance = Config::aiProvider() === 'vertex' ? new VertexAI() : new MockAI();
        }
        return self::$instance;
    }

    /** For tests: swap the provider. */
    public static function set(?AIProvider $provider): void
    {
        self::$instance = $provider;
    }

    /** Never trust model output blindly: strip code fences, find the JSON object, insist on an object. */
    public static function parseJson(?string $text): array
    {
        $text = trim((string) $text);
        if ($text === '') {
            throw new TransientAIError('Model returned an empty response.');
        }
        $clean = trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/m', '', $text));
        $data = json_decode($clean, true);
        if (!is_array($data)) {
            $start = strpos($clean, '{');
            $end = strrpos($clean, '}');
            if ($start === false || $end === false || $end <= $start) {
                throw new TransientAIError('Model returned non-JSON output.');
            }
            $data = json_decode(substr($clean, $start, $end - $start + 1), true);
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new TransientAIError('Model returned JSON that is not an object.');
        }
        return $data;
    }

    /** Coerce the fields the database columns depend on into safe shapes. */
    public static function normalize(array $data, string $filename): array
    {
        $data['title'] = mb_substr((string) ($data['title'] ?? '') ?: $filename, 0, 300);
        $data['summary'] = mb_substr((string) ($data['summary'] ?? ''), 0, 5000);
        $raw = $data['tags'] ?? [];
        if (is_string($raw)) {
            $raw = preg_split('/[,;]/', $raw) ?: [];
        }
        $tags = [];
        foreach ((array) $raw as $t) {
            $t = mb_strtolower(ltrim(trim((string) (is_scalar($t) ? $t : '')), '#'));
            if ($t !== '' && !in_array($t, $tags, true)) {
                $tags[] = mb_substr($t, 0, 60);
            }
        }
        $data['tags'] = array_slice($tags, 0, 25);
        if (array_key_exists('transcript', $data) && $data['transcript'] !== null) {
            $data['transcript'] = (string) $data['transcript'];
        }
        return $data;
    }

    public static function embeddingText(array $r): string
    {
        $parts = [$r['title'] ?? '', $r['summary'] ?? '', implode(' ', $r['tags'] ?? [])];
        foreach (['key_points', 'objects', 'features', 'listing_description', 'headline', 'scene', 'room_type', 'entities'] as $k) {
            if (!isset($r[$k])) continue;
            $parts[] = is_array($r[$k]) ? implode(' ', array_map(static fn($x) => is_scalar($x) ? (string) $x : json_encode($x), $r[$k])) : (string) $r[$k];
        }
        if (!empty($r['transcript'])) {
            $parts[] = mb_substr((string) $r['transcript'], 0, 4000);
        }
        return mb_substr(implode("\n", array_filter($parts, static fn($p) => $p !== '')), 0, 8000);
    }

    /** multimodalembedding@001 only reads a short text input; keep it tight. */
    public static function shortCaption(array $r, int $words = 24): string
    {
        $text = trim(($r['title'] ?? '') . ' ' . implode(' ', array_slice($r['tags'] ?? [], 0, 10)));
        return implode(' ', array_slice(preg_split('/\s+/', $text) ?: [], 0, $words));
    }
}

// ---------------------------------------------------------------------------
// Mock provider: free, offline, deterministic; follows the same schemas
// ---------------------------------------------------------------------------
final class MockAI implements AIProvider
{
    public function modelVersion(): string { return 'mock-1'; }

    private static function hashEmbed(string $text, int $dim): array
    {
        $vec = array_fill(0, $dim, 0.0);
        preg_match_all('/[a-z0-9]{2,}/', strtolower($text), $m);
        foreach ($m[0] as $tok) {
            $vec[crc32($tok) % $dim] += 1.0;
        }
        $norm = sqrt(array_sum(array_map(static fn($v) => $v * $v, $vec)));
        if ($norm == 0.0) {
            $vec[0] = 1.0;
            return $vec;
        }
        return array_map(static fn($v) => $v / $norm, $vec);
    }

    private static function fill(array $schema, string $key, array $ctx): mixed
    {
        $type = $schema['type'];
        if ($type === 'OBJECT') {
            $out = [];
            foreach ($schema['properties'] as $k => $sub) {
                $out[$k] = self::fill($sub, $k, $ctx);
            }
            return $out;
        }
        if ($type === 'ARRAY') {
            if ($key === 'tags') return $ctx['tags'];
            if ($schema['items']['type'] === 'OBJECT') {
                return [self::fill($schema['items'], $key, $ctx), self::fill($schema['items'], $key, $ctx)];
            }
            $label = str_replace('_', ' ', $key);
            return ["{$label} 1", "{$label} 2"];
        }
        if ($type === 'BOOLEAN') return true;
        if ($type === 'INTEGER') return 7;
        if (isset($schema['enum'])) return $schema['enum'][0];
        return match ($key) {
            'title' => $ctx['title'],
            'summary' => $ctx['summary'],
            'transcript' => "(mock transcript of {$ctx['filename']})",
            default => 'mock ' . str_replace('_', ' ', $key),
        };
    }

    public function analyze(array $task, string $bytes, string $mime, string $filename, string $kind): array
    {
        preg_match_all('/[a-z]{2,}/', strtolower(pathinfo($filename, PATHINFO_FILENAME)), $m);
        $words = $m[0];
        $ctx = [
            'filename' => $filename,
            'title' => $words ? ucwords(implode(' ', $words)) : $filename,
            'summary' => "Mock {$kind} analysis of {$filename} (" . number_format(strlen($bytes))
                . ' bytes). Set AI_PROVIDER=vertex for real Gemini output.',
            'tags' => array_values(array_slice(array_unique([...$words, $kind, 'mock']), 0, 12)),
        ];
        return self::fill($task['schema'], '', $ctx);
    }

    public function embedText(string $text, bool $isQuery = false): array { return self::hashEmbed($text, AI::TEXT_DIM); }
    public function embedImage(string $bytes, string $mime): ?array { return self::hashEmbed(sha1($bytes), AI::MM_DIM); }
    public function embedMultimodalText(string $text): array { return self::hashEmbed($text, AI::MM_DIM); }
}

// ---------------------------------------------------------------------------
// Vertex AI provider (google/cloud-ai-platform PHP SDK, REST transport)
// ---------------------------------------------------------------------------
final class VertexAI implements AIProvider
{
    private const TRANSIENT = ['RESOURCE_EXHAUSTED', 'UNAVAILABLE', 'DEADLINE_EXCEEDED', 'INTERNAL', 'ABORTED', 'UNKNOWN'];
    private const MM_IMAGE_MIMES = ['image/jpeg', 'image/png'];

    private string $project;
    private array $clients = [];

    public function __construct()
    {
        $project = Config::gcpProject();
        if (!$project) {
            throw new RuntimeException('GCP_PROJECT_ID must be set when AI_PROVIDER=vertex.');
        }
        $this->project = $project;
    }

    public function modelVersion(): string { return Config::geminiModel(); }

    /** One client per location; on Cloud Run credentials come from the attached service account. */
    private function client(string $location): PredictionServiceClient
    {
        if (!isset($this->clients[$location])) {
            $host = $location === 'global' ? 'aiplatform.googleapis.com' : "{$location}-aiplatform.googleapis.com";
            $this->clients[$location] = new PredictionServiceClient(['apiEndpoint' => $host, 'transport' => 'rest']);
        }
        return $this->clients[$location];
    }

    private function model(string $location, string $model): string
    {
        return "projects/{$this->project}/locations/{$location}/publishers/google/models/{$model}";
    }

    /** Exponential backoff with jitter for 429/5xx; everything else is permanent. */
    private function withRetry(callable $fn): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $fn();
            } catch (\Google\ApiCore\ApiException $e) {
                $transient = in_array($e->getStatus(), self::TRANSIENT, true);
                if ($transient && $attempt < 4) {
                    $delay = min(30, 2 ** $attempt) * (0.5 + mt_rand() / mt_getrandmax() / 2);
                    error_log("Vertex AI {$e->getStatus()}, retry {$attempt} in " . round($delay, 1) . 's');
                    usleep((int) ($delay * 1_000_000));
                    continue;
                }
                $msg = "Vertex AI {$e->getStatus()}: " . $e->getBasicMessage();
                throw $transient ? new TransientAIError($msg, 0, $e) : new PermanentAIError($msg, 0, $e);
            } catch (\GuzzleHttp\Exception\TransferException $e) {
                if ($attempt < 4) {
                    usleep(1_000_000 * 2 ** $attempt);
                    continue;
                }
                throw new TransientAIError('Network error calling Vertex AI: ' . $e->getMessage(), 0, $e);
            }
        }
    }

    private static function schemaProto(array $s): Schema
    {
        $proto = new Schema();
        $proto->setType($s['type'] === 'ARRAY' ? Type::PBARRAY : constant(Type::class . '::' . $s['type']));
        if (isset($s['items'])) $proto->setItems(self::schemaProto($s['items']));
        if (isset($s['properties'])) {
            $props = [];
            foreach ($s['properties'] as $k => $sub) {
                $props[$k] = self::schemaProto($sub);
            }
            $proto->setProperties($props);
        }
        if (isset($s['required'])) $proto->setRequired($s['required']);
        if (isset($s['enum'])) $proto->setEnum($s['enum']);
        return $proto;
    }

    public function analyze(array $task, string $bytes, string $mime, string $filename, string $kind): array
    {
        $location = Config::geminiLocation();
        $content = (new Content())->setRole('user')->setParts([
            (new Part())->setInlineData((new Blob())->setMimeType($mime)->setData($bytes)),
            (new Part())->setText($task['prompt']),
        ]);
        $config = (new GenerationConfig())
            ->setResponseMimeType('application/json')
            ->setResponseSchema(self::schemaProto($task['schema']))
            ->setTemperature(0.2)
            ->setMaxOutputTokens(16384);
        $request = (new GenerateContentRequest())
            ->setModel($this->model($location, Config::geminiModel()))
            ->setContents([$content])
            ->setGenerationConfig($config);

        $response = $this->withRetry(fn() => $this->client($location)->generateContent($request));

        $feedback = $response->getPromptFeedback();
        if ($feedback && $feedback->getBlockReason()) {
            throw new PermanentAIError('Blocked by safety filters: ' . $feedback->getBlockReasonMessage());
        }
        $candidates = $response->getCandidates();
        if (count($candidates) === 0) {
            throw new TransientAIError('Model returned no candidates.');
        }
        $candidate = $candidates[0];
        $text = '';
        if ($candidate->getContent()) {
            foreach ($candidate->getContent()->getParts() as $part) {
                $text .= $part->getText();
            }
        }
        if (trim($text) === '' && in_array($candidate->getFinishReason(), [3, 6, 7], true)) { // SAFETY, BLOCKLIST, PROHIBITED_CONTENT
            throw new PermanentAIError('Response blocked by safety filters.');
        }
        return AI::parseJson($text);
    }

    private function predict(string $model, array $instance, array $parameters): array
    {
        $location = Config::embedLocation();
        $request = (new PredictRequest())
            ->setEndpoint($this->model($location, $model))
            ->setInstances([self::toValue($instance)])
            ->setParameters(self::toValue($parameters));
        $response = $this->withRetry(fn() => $this->client($location)->predict($request));
        return self::fromValue($response->getPredictions()[0]);
    }

    public function embedText(string $text, bool $isQuery = false): array
    {
        $pred = $this->predict(Config::textEmbedModel(),
            ['content' => $text, 'task_type' => $isQuery ? 'RETRIEVAL_QUERY' : 'RETRIEVAL_DOCUMENT'],
            ['outputDimensionality' => AI::TEXT_DIM, 'autoTruncate' => true]);
        return array_map('floatval', $pred['embeddings']['values']);
    }

    public function embedImage(string $bytes, string $mime): ?array
    {
        if (!in_array($mime, self::MM_IMAGE_MIMES, true)) {
            return null;
        }
        $pred = $this->predict(Config::mmEmbedModel(),
            ['image' => ['bytesBase64Encoded' => base64_encode($bytes)]], ['dimension' => AI::MM_DIM]);
        return array_map('floatval', $pred['imageEmbedding']);
    }

    public function embedMultimodalText(string $text): array
    {
        $pred = $this->predict(Config::mmEmbedModel(), ['text' => $text], ['dimension' => AI::MM_DIM]);
        return array_map('floatval', $pred['textEmbedding']);
    }

    // -- google.protobuf.Value <-> PHP arrays -----------------------------------
    private static function toValue(mixed $v): Value
    {
        $value = new Value();
        if (is_array($v) && array_is_list($v)) {
            $list = new ListValue();
            $list->setValues(array_map([self::class, 'toValue'], $v));
            $value->setListValue($list);
        } elseif (is_array($v)) {
            $fields = [];
            foreach ($v as $k => $item) {
                $fields[(string) $k] = self::toValue($item);
            }
            $value->setStructValue((new Struct())->setFields($fields));
        } elseif (is_bool($v)) {
            $value->setBoolValue($v);
        } elseif (is_int($v) || is_float($v)) {
            $value->setNumberValue((float) $v);
        } elseif ($v === null) {
            $value->setNullValue(0);
        } else {
            $value->setStringValue((string) $v);
        }
        return $value;
    }

    private static function fromValue(Value $v): mixed
    {
        switch ($v->getKind()) {
            case 'struct_value':
                $out = [];
                foreach ($v->getStructValue()->getFields() as $k => $item) {
                    $out[$k] = self::fromValue($item);
                }
                return $out;
            case 'list_value':
                $out = [];
                foreach ($v->getListValue()->getValues() as $item) {
                    $out[] = self::fromValue($item);
                }
                return $out;
            case 'number_value': return $v->getNumberValue();
            case 'string_value': return $v->getStringValue();
            case 'bool_value': return $v->getBoolValue();
            default: return null;
        }
    }
}
