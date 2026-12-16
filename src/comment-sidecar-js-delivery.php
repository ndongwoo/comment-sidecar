<?php
include_once __DIR__ . "/common.php";

function deliverJsWithTranslationsAndPath(){
    header('Content-Type: application/javascript; charset=UTF-8');
    $language = resolveTranslationLanguage($_GET['lang'] ?? null);
    header("Content-Language: $language");
    $translations = readTranslations($language);

    $jsTemplate = __DIR__ . '/comment-sidecar.js';
    if (!file_exists($jsTemplate)) {
        throw new RuntimeException("JavaScript template is unavailable.");
    }

    $page = file_get_contents($jsTemplate);
    if ($page === false) {
        throw new RuntimeException("JavaScript template could not be read.");
    }

    // Every value is inserted as a JSON literal, so quotes, backticks or "${" in a
    // translation or setting cannot break the script. strtr() replaces in a single pass:
    // placeholders inside inserted values are never replaced again.
    echo strtr($page, [
        '{{BASE_PATH}}' => toJsLiteral(BASE_URL . 'comment-sidecar.php'),
        '{{SITE}}' => toJsLiteral(SITE),
        '{{LANGUAGE}}' => toJsLiteral($language),
        '{{TEXT}}' => toJsLiteral($translations),
        '{{FORM_HTML}}' => toJsLiteral(renderFormTemplate($translations)),
        '{{BUTTON_CSS_CLASSES_ADD_COMMENT}}' => toJsLiteral(BUTTON_CSS_CLASSES_ADD_COMMENT),
        '{{BUTTON_CSS_CLASSES_REPLY}}' => toJsLiteral(BUTTON_CSS_CLASSES_REPLY),
    ]);
}

function toJsLiteral($value): string {
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/**
 * The form template is HTML: translations are inserted HTML-escaped (also into attributes like placeholder).
 */
function renderFormTemplate(array $translations): string {
    $formTemplateFile = __DIR__ . '/form-templates/'. FORM_TEMPLATE .'.html';

    if (!file_exists($formTemplateFile)) {
        throw new RuntimeException("Form template is unavailable.");
    }

    $content = file_get_contents($formTemplateFile);
    if ($content === false) {
        throw new RuntimeException("Form template could not be read.");
    }

    $replacements = [];
    foreach ($translations as $key => $translation) {
        $replacements['{{' . $key . '}}'] = htmlspecialchars((string) $translation, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
    return strtr($content, $replacements);
}

try {
    deliverJsWithTranslationsAndPath();
} catch (Throwable $ex) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    error_log(
        "Widget delivery failed: "
        . get_class($ex)
        . ": "
        . $ex->getMessage()
    );
    echo INTERNAL_SERVER_ERROR_MESSAGE;
}
