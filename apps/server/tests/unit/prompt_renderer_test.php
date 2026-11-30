<?php

declare(strict_types=1);

use app\service\PromptRenderer;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

function assertPromptRenderer(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$renderer = new PromptRenderer();
assertPromptRenderer(
    $renderer->render('商品：{product_name}', ['{product_name}' => '原木花架']) === '商品：原木花架',
    'Declared prompt variable was not rendered.'
);

$missingFailed = false;
try {
    $renderer->render('商品：{product_name}；语言：{language}', ['{product_name}' => '原木花架']);
} catch (RuntimeException $exception) {
    $missingFailed = str_contains($exception->getMessage(), '{language}');
}
assertPromptRenderer($missingFailed, 'A missing prompt variable did not fail explicitly.');

$invalidDeclarationFailed = false;
try {
    $renderer->render('商品：{product_name}', ['product_name' => '原木花架']);
} catch (RuntimeException $exception) {
    $invalidDeclarationFailed = str_contains($exception->getMessage(), '变量声明无效');
}
assertPromptRenderer($invalidDeclarationFailed, 'An undeclared prompt key was silently accepted.');

assertPromptRenderer(
    $renderer->render('只返回 JSON：{"ok":true,"items":[]}', []) === '只返回 JSON：{"ok":true,"items":[]}',
    'JSON object braces were mistaken for prompt placeholders.'
);

echo "Prompt renderer unit test completed successfully.\n";
