<?php
declare(strict_types=1);

/*
 * Fast unit tests, no database or network needed:  php tests/run_tests.php
 * (Plain assertions instead of PHPUnit, so there is nothing extra to install.)
 */
require_once __DIR__ . '/../shared/bootstrap.php';

$passed = 0;
$failed = 0;
function check(string $name, bool $ok): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? "  ok   " : "  FAIL ") . $name . "\n";
}
function throws(callable $fn, string $class): bool
{
    try { $fn(); } catch (Throwable $e) { return $e instanceof $class; }
    return false;
}

$samples = __DIR__ . '/../samples';

echo "Media detection (by content, not by name)\n";
check('PNG detected as image', Media::detect(file_get_contents("$samples/sunny-kitchen-window.png"), 'renamed.pdf')['kind'] === 'image');
check('PDF detected as pdf', Media::detect(file_get_contents("$samples/home-inspection-report.pdf"))['kind'] === 'pdf');
check('WAV detected as audio/wav', Media::detect(file_get_contents("$samples/open-house-voice-memo.wav"))['mime'] === 'audio/wav');
check('plain text rejected', Media::detect('just some text', 'x.txt')['kind'] === null);

echo "Catalog\n";
check('media-insights accepts audio', Catalog::accepts('media-insights', 'audio'));
check('disclosure-digest accepts pdf', Catalog::accepts('disclosure-digest', 'pdf'));
check('photo-qa rejects pdf', !Catalog::accepts('photo-qa', 'pdf'));
check('unknown service rejected', !Catalog::accepts('nope', 'image'));
$allOk = true;
foreach (Catalog::SERVICES as $id => $svc) {
    foreach ($svc['kinds'] as $kind) {
        $t = Catalog::task($id, $kind);
        $allOk = $allOk && $t['prompt'] !== '' && $t['schema']['type'] === 'OBJECT'
            && !array_diff(['title', 'summary', 'tags'], array_keys($t['schema']['properties']));
    }
}
check('every service/kind has a prompt and a schema with title/summary/tags', $allOk);
check('unsupported service/kind throws', throws(fn() => Catalog::task('photo-qa', 'audio'), InvalidArgumentException::class));

echo "AI JSON handling\n";
check('strips ```json fences', AI::parseJson("```json\n{\"title\":\"x\"}\n```") === ['title' => 'x']);
check('extracts object from chatter', AI::parseJson('Sure! {"title":"y"} hope that helps')['title'] === 'y');
foreach (['' => 'empty', 'no json here' => 'non-JSON', '[1,2]' => 'a list'] as $bad => $label) {
    check("rejects {$label} as transient", throws(fn() => AI::parseJson($bad), TransientAIError::class));
}
$n = AI::normalize(['tags' => '#Kitchen, Island; kitchen', 'summary' => null], 'f.png');
check('normalize fills title, cleans + dedupes tags', $n['title'] === 'f.png' && $n['tags'] === ['kitchen', 'island'] && $n['summary'] === '');
check('short caption is <= 24 words', count(explode(' ', AI::shortCaption(['title' => str_repeat('a ', 50), 'tags' => []]))) <= 24);

echo "Mock AI matches every schema\n";
$mock = new MockAI();
$shapeOk = true;
foreach (Catalog::SERVICES as $id => $svc) {
    foreach ($svc['kinds'] as $kind) {
        $t = Catalog::task($id, $kind);
        $out = $mock->analyze($t, '123', 'x', 'sunny-kitchen.png', $kind);
        $shapeOk = $shapeOk && array_keys($out) === array_keys($t['schema']['properties']);
    }
}
check('mock output keys == schema properties', $shapeOk);
check('text embedding is 768-d', count($mock->embedText('hello')) === 768);
check('multimodal embedding is 1408-d', count($mock->embedMultimodalText('hello')) === 1408);
check('pgvector literal format', Database::vector([0.5, -1, 2]) === '[0.5,-1,2]');

echo "Storage keys\n";
$key = StoragePaths::objectKey('2b1c6f0e-2c9e-4c1a-9a5e-1f2d3c4b5a69', '../../etc/My Photo!.JPG');
check('path traversal + odd characters neutralised', $key === 'uploads/2b1c6f0e-2c9e-4c1a-9a5e-1f2d3c4b5a69/My_Photo_.JPG');
check('asset id parsed back from object key', StoragePaths::assetIdFromKey($key) === '2b1c6f0e-2c9e-4c1a-9a5e-1f2d3c4b5a69');
check('foreign object ignored', StoragePaths::assetIdFromKey('other/thing.png') === null);
$ls = new LocalStorage('/tmp/sa-test-root');
check('local storage refuses paths outside upload dir', throws(fn() => $ls->read('/etc/passwd'), RuntimeException::class));

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed ? 1 : 0);
