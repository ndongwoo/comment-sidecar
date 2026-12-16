<?php
include_once __DIR__ . "/common.php";

/**
 * HTTP endpoint
 * GET unsubscribe.php?commentId=<comment_id>&unsubscribeToken=<token>
 *       shows a confirmation page. It changes nothing, because mail security scanners
 *       (e.g. Outlook Safe Links) open links in e-mails before the recipient does.
 * POST unsubscribe.php with form fields commentId and unsubscribeToken
 *       disables the subscription and deletes the e-mail address. Idempotent.
 */
function main() {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    try {
        switch ($method) {
            case 'GET': {
                showConfirmationPage(readUnsubscribeParameters($_GET));
                break;
            }
            case 'POST': {
                unsubscribe(readUnsubscribeParameters($_POST));
                break;
            }
            default: {
                header('Allow: GET, POST');
                http_response_code(405);
                echo "Method not allowed.";
                break;
            }
        }
    } catch (Throwable $ex) {
        sendJsonErrorResponse($ex);
    }
}

function readUnsubscribeParameters(array $parameters): array {
    $commentId = $parameters['commentId'] ?? null;
    $token = $parameters['unsubscribeToken'] ?? null;
    if (!is_string($commentId) || trim($commentId) === ''
        || !is_string($token) || trim($token) === '') {
        throw new InvalidRequestException("Please submit both query parameters 'commentId' and 'unsubscribeToken'");
    }
    return ['commentId' => $commentId, 'unsubscribeToken' => $token];
}

function showConfirmationPage(array $parameters) {
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    $commentId = escapeHtml($parameters['commentId']);
    $token = escapeHtml($parameters['unsubscribeToken']);
    echo <<<HTML
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<meta name="robots" content="noindex">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Unsubscribe</title>
</head>
<body>
<form method="post" action="unsubscribe.php">
<p>Do you no longer want to receive e-mail notifications about replies to your comment? Your e-mail address will be deleted.</p>
<input type="hidden" name="commentId" value="{$commentId}">
<input type="hidden" name="unsubscribeToken" value="{$token}">
<button type="submit">Unsubscribe</button>
</form>
</body>
</html>
HTML;
}

function escapeHtml(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function unsubscribe(array $parameters) {
    sleep(max(0, (int) UNSUBSCRIBE_DELAY_SECONDS)); // delay brute force attacks
    header('Content-Type: text/plain; charset=UTF-8');
    $handler = connect();
    $stmt = $handler->prepare("UPDATE comments SET subscribed = false, email = null WHERE id = :commentId and unsubscribe_token = :unsubscribeToken;");
    $stmt->bindValue(":commentId", $parameters['commentId']);
    $stmt->bindValue(":unsubscribeToken", $parameters['unsubscribeToken']);
    $stmt->execute();
    if ($stmt->rowCount() === 0){
        echo "Nothing has been updated. Either the comment doesn't exist or the unsubscribe token is invalid.";
    }
    if ($stmt->rowCount() === 1){
        echo "You have been unsubscribed successfully. Your e-mail address has been deleted.";
    }
    $handler = null; //close connection
}

main();
