<?php
include_once __DIR__ . "/common.php";

/**
 * HTTP endpoints
 * GET comment-sidecar.php?site=<site>&pageId=<stable-page-id>
 *      get comments by explicit stable page id
 * GET comment-sidecar.php?site=<site>&path=<path>
 *      get comments using the legacy path-based thread key
 * POST comment-sidecar.php with comment JSON
 *      create a new comment
 */
function main() {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    header('Content-Type: application/json; charset=UTF-8');
    setCORSHeader();
    $rateLimiter = new RateLimiter();
    try {
        switch ($method) {
            case 'GET': {
                echo getCommentsAsJson();
                break;
            }
            case 'POST': {
                enforceClientIpBlocklist();
                $comment = json_decode(file_get_contents('php://input'), true);
                if (!is_array($comment)) {
                    throw new InvalidRequestException("Request body must contain a valid JSON object.");
                }
                checkForSpam($comment);
                validatePostedComment($comment);
                validateBrowserOriginForSite($comment);
                validateSiteIsAllowed($comment);
                validateReplyTarget($comment);

                $rateLimiter->cleanUpExpiredRequests();

                $connection = Database::getConnection();
                $connection->beginTransaction();
                try {
                    $rateLimiter->reserveRequest();
                    $createdId = createComment($comment);
                    $connection->commit();
                } catch (Throwable $ex) {
                    if ($connection->inTransaction()) {
                        $connection->rollBack();
                    }
                    throw $ex;
                }

                // the comment is stored: a failing notification must not turn this into an error
                // response, or the commenter retries and runs into the rate limit
                sendNotificationSafely('sendNotificationToAdminViaMail', $comment);
                if (hasReplyTarget($comment)){
                    sendNotificationSafely('sendNotificationToParentAuthorViaMail', $comment);
                }
                http_response_code(201);
                echo ' { "id" : '. $createdId .' } ';
                break;
            }
            case 'OPTIONS': {
                //preflight requests for CORS checks will appear, but the required headers have already been set.
                //this case is just for documentation
                break;
            }
            default: {
                header('Allow: GET, POST, OPTIONS');
                http_response_code(405);
                echo json_encode([ "message" => "Method not allowed." ]);
                break;
            }
        }
    } catch (Throwable $ex) {
        sendJsonErrorResponse($ex);
    }
}

function sendNotificationSafely(callable $send, $comment) {
    try {
        $send($comment);
    } catch (Throwable $ex) {
        error_log("Notification failed: " . get_class($ex) . ": " . $ex->getMessage());
    }
}

function setCORSHeader() {
    // the response depends on Origin; caches must not serve one origin's CORS headers to another
    header('Vary: Origin');
    $http_origin = $_SERVER['HTTP_ORIGIN'] ?? null;
    if ($http_origin !== null && in_array($http_origin, ALLOWED_ACCESSING_SITES, true)) {
        header("Access-Control-Allow-Origin: $http_origin");
        header('Access-Control-Allow-Methods: GET, POST');
        header('Access-Control-Allow-Headers: Content-Type');
    }
}

function validateBrowserOriginForSite($comment) {
    $httpOrigin = $_SERVER['HTTP_ORIGIN'] ?? null;

    // Preserve direct/server-to-server clients that do not send Origin.
    // Origin binding is a browser isolation control, not API authentication.
    if ($httpOrigin === null || trim($httpOrigin) === '') {
        return;
    }

    if (!in_array($httpOrigin, ALLOWED_ACCESSING_SITES, true)) {
        throw new ForbiddenRequestException(
            "Origin is not allowed to write comments."
        );
    }

    $requestOrigin = normalizeHttpOrigin($httpOrigin);
    $siteOrigin = normalizeHttpOrigin($comment['site']);

    if ($requestOrigin === null
        || $siteOrigin === null
        || $requestOrigin !== $siteOrigin) {
        throw new ForbiddenRequestException(
            "Origin is not allowed to write to this site."
        );
    }
}

/**
 * Requests without an Origin header (direct clients, but also most spam bots) skip the browser
 * origin binding above. They may still only write comments for one of ALLOWED_ACCESSING_SITES.
 * Compared by normalized origin, so a site like "https://example.com:443/blog" matches
 * "https://example.com". Disable with RESTRICT_SITES_TO_ALLOWED_ORIGINS = false.
 */
function validateSiteIsAllowed($comment) {
    if (!restrictSitesToAllowedOrigins()) {
        return;
    }

    $siteOrigin = normalizeHttpOrigin($comment['site']);
    if ($siteOrigin === null || !in_array($siteOrigin, allowedSiteOrigins(), true)) {
        throw new ForbiddenRequestException(
            "Comments for this site are not accepted."
        );
    }
}

function restrictSitesToAllowedOrigins(): bool {
    return !defined('RESTRICT_SITES_TO_ALLOWED_ORIGINS')
        || constant('RESTRICT_SITES_TO_ALLOWED_ORIGINS') !== false;
}

function allowedSiteOrigins(): array {
    $origins = [];
    foreach (ALLOWED_ACCESSING_SITES as $allowedSite) {
        $origin = normalizeHttpOrigin($allowedSite);
        if ($origin !== null) {
            $origins[] = $origin;
        }
    }
    return $origins;
}

function normalizeHttpOrigin($value) {
    if (!is_string($value) || trim($value) === '') {
        return null;
    }

    $parts = parse_url($value);
    if ($parts === false
        || !isset($parts['scheme'])
        || !isset($parts['host'])) {
        return null;
    }

    $scheme = strtolower($parts['scheme']);
    if ($scheme !== 'http' && $scheme !== 'https') {
        return null;
    }

    $host = strtolower($parts['host']);
    $port = $parts['port'] ?? null;

    if (($scheme === 'http' && $port === 80)
        || ($scheme === 'https' && $port === 443)) {
        $port = null;
    }

    return $scheme . '://' . $host
        . ($port === null ? '' : ':' . $port);
}

function isInvalidReplyToId($ex){
    return strpos($ex->getMessage(), 'replyTo_refers_to_existing_id') !== false;
}

function getCommentsAsJson() {
    if (!isset($_GET['site']) || !is_string($_GET['site']) || trim($_GET['site']) === '') {
        throw new InvalidRequestException("Please submit both query parameters 'site' and 'path'");
    }

    $site = $_GET['site'];
    if (utf8Length($site) > 255) {
        throw new InvalidRequestException("site value exceeds maximal length of 255");
    }

    $pageId = $_GET['pageId'] ?? null;

    if (is_string($pageId) && trim($pageId) !== '') {
        if (utf8Length($pageId) > 170) {
            throw new InvalidRequestException("pageId value exceeds maximal length of 170");
        }

        $stmt = Database::getConnection()->prepare(
            "SELECT id, author, content, email, reply_to, site, path, page_id, unix_timestamp(creation_date) as creationTimestamp
             FROM comments
             WHERE site = :site and page_id = :page_id
             ORDER BY creation_date desc;"
        );
        $stmt->bindParam(":site", $site);
        $stmt->bindParam(":page_id", $pageId);
    } else {
        if (!isset($_GET['path']) || !is_string($_GET['path']) || trim($_GET['path']) === '') {
            throw new InvalidRequestException("Please submit both query parameters 'site' and 'path'");
        }

        $path = $_GET['path'];
        $stmt = Database::getConnection()->prepare(
            "SELECT id, author, content, email, reply_to, site, path, page_id, unix_timestamp(creation_date) as creationTimestamp
             FROM comments
             WHERE site = :site and path = :path and page_id IS NULL
             ORDER BY creation_date desc;"
        );
        $stmt->bindParam(":site", $site);
        $stmt->bindParam(":path", $path);
    }

    $stmt->execute();
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    return mapToJson($results);
}

const ROOT = "ROOT";

function mapToJson($results) {
    if ($results == null){
        return json_encode([]);
    }
    $replyToIdToCommentsMap = createReplyIdToCommentsMap($results);
    $rootComments = $replyToIdToCommentsMap[ROOT] ?? [];
    nestRepliesIntoTheirParentComments($rootComments, $replyToIdToCommentsMap);
    return json_encode($rootComments);
}

function nestRepliesIntoTheirParentComments(&$comments, $replyToIdToCommentsMap) {
    //run over comments and see if there is an map entries for this id
    foreach ($comments as &$comment) {
        $id = $comment['id'];
        if (isset($replyToIdToCommentsMap[$id])) {
            $comment['replies'] = $replyToIdToCommentsMap[$id];
            nestRepliesIntoTheirParentComments($comment['replies'], $replyToIdToCommentsMap);
        }
    }
}

function createReplyIdToCommentsMap($results) {
    $replyToIdToCommentsMap = array(); // comment id -> comments having this id as replyTo
    foreach ($results as $result) {
        $replyToId = isset($result['reply_to']) ? $result['reply_to'] : ROOT;
        if (!isset($replyToIdToCommentsMap[$replyToId])) {
            $replyToIdToCommentsMap[$replyToId] = array();
        }
        $replyToIdToCommentsMap[$replyToId][] = array(
            'id' => $result['id'],
            'author' => $result['author'],
            'content' => $result['content'],
            'creationTimestamp' => $result['creationTimestamp']
        );
    }
    return $replyToIdToCommentsMap;
}

function validateReplyTarget($comment) {
    if (!array_key_exists('replyTo', $comment)
        || $comment['replyTo'] === null
        || $comment['replyTo'] === '') {
        return;
    }

    $stmt = Database::getConnection()->prepare(
        "SELECT site, path, page_id
         FROM comments
         WHERE id = :reply_to;"
    );
    $stmt->bindValue(':reply_to', $comment['replyTo']);
    $stmt->execute();
    $parent = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($parent === false) {
        throw new InvalidRequestException(
            "The replyTo value '".$comment["replyTo"]."' refers to a not existing id."
        );
    }

    if ($parent['site'] !== $comment['site']) {
        throw new InvalidRequestException(
            "replyTo must refer to a comment in the same thread."
        );
    }

    $pageId = null;
    if (isset($comment['pageId'])
        && is_string($comment['pageId'])
        && trim($comment['pageId']) !== '') {
        $pageId = $comment['pageId'];
    }

    if ($pageId !== null) {
        if ($parent['page_id'] !== $pageId) {
            throw new InvalidRequestException(
                "replyTo must refer to a comment in the same thread."
            );
        }
        return;
    }

    if ($parent['page_id'] !== null
        || $parent['path'] !== $comment['path']) {
        throw new InvalidRequestException(
            "replyTo must refer to a comment in the same thread."
        );
    }
}

/**
 * replyTo is optional: missing, null and "" all mean "not a reply" (as in checkReplyToValue()).
 * "" must not reach the INSERT: the int column rejects it in strict SQL mode.
 */
function hasReplyTarget($comment): bool {
    return isset($comment['replyTo']) && $comment['replyTo'] !== '';
}

function createComment($comment) {
    try {
        $stmt = Database::getConnection()->prepare("INSERT INTO comments (author, email, content, reply_to, site, path, page_id, subscribed, unsubscribe_token) VALUES (:author, :email, :content, :reply_to, :site, :path, :page_id, :subscribed, :unsubscribe_token);");
        $author = htmlspecialchars($comment["author"], ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8');
        $content = htmlspecialchars($comment["content"], ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8');
        $email = normalizeOptionalEmail($comment["email"] ?? null);
        $replyTo = hasReplyTarget($comment) ? $comment["replyTo"] : null;
        $pageId = null;
        if (isset($comment["pageId"])
            && is_string($comment["pageId"])
            && trim($comment["pageId"]) !== '') {
            $pageId = $comment["pageId"];
        }
        $subscribed = ($email !== null);
        $stmt->bindParam(':author', $author);
        $stmt->bindParam(':email', $email); // optional. can be null
        $stmt->bindParam(':content', $content);
        $stmt->bindParam(':reply_to', $replyTo);
        $stmt->bindParam(':site', $comment["site"]);
        $stmt->bindParam(':path', $comment["path"]);
        $stmt->bindParam(':page_id', $pageId);
        $stmt->bindValue(':subscribed', $subscribed, PDO::PARAM_BOOL);
        $stmt->bindValue(':unsubscribe_token', generateUnsubscribeToken());
        $stmt->execute();
        $createdId = Database::getConnection()->lastInsertId();
        return $createdId;
    } catch (PDOException $ex){
        if (isInvalidReplyToId($ex)) {
            throw new InvalidRequestException("The replyTo value '".$comment["replyTo"]."' refers to a not existing id.");
        }
        throw $ex;
    }
}

function generateUnsubscribeToken(): string {
    return bin2hex(random_bytes(32));
}

function checkForSpam($comment) {
    if (!isset($comment['url'])) {
        return;
    }
    if (!is_string($comment['url'])) {
        throw new InvalidRequestException("url must be a string.");
    }
    if (trim($comment['url']) !== '') {
       throw new InvalidRequestException("");
    }
}

// The escaped content is stored in a TEXT column (max. 65,535 bytes). htmlspecialchars()
// grows a character to at most 6 bytes ("&quot;"), so 10,000 characters always fit.
const CONTENT_MAX_LENGTH = 10000;

function validatePostedComment($comment){
    checkExistence($comment, 'author');
    checkExistence($comment, 'content');
    checkExistence($comment, 'site');
    checkExistence($comment, 'path');
    checkMaxLength($comment, 'content', CONTENT_MAX_LENGTH);
    checkMaxLength($comment, 'author', 40);
    checkMaxLength($comment, 'email', 254);
    checkMaxLength($comment, 'site', 255);
    checkMaxLength($comment, 'path', 500);
    checkMaxLength($comment, 'pageId', 170);
    checkMaxLength($comment, 'language', 20);
    checkLanguageTag($comment);
    checkReplyToValue($comment);
    checkNoMailHeaderNewlines($comment, 'author');
    checkNoMailHeaderNewlines($comment, 'email');
    checkNoMailHeaderNewlines($comment, 'path');
    checkEmailFormat($comment);
}

function checkEmailFormat($comment) {
    $email = normalizeOptionalEmail($comment['email'] ?? null);
    if ($email === null) {
        return;
    }
    if (!isValidEmailAddress($email)) {
        throw new InvalidRequestException("email must be a valid e-mail address.");
    }
}

/**
 * The e-mail address is optional: a missing, null, empty or blank value means "no address".
 */
function normalizeOptionalEmail($value): ?string {
    if (!is_string($value)) {
        return null;
    }
    $value = trim($value);
    return $value === '' ? null : $value;
}

/**
 * Exactly one plain address. Rejects lists like "a@x.com,b@y.com" that mail() would
 * otherwise deliver to every listed recipient.
 */
function isValidEmailAddress($value): bool {
    return is_string($value)
        && !containsMailHeaderNewline($value)
        && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
}

function checkLanguageTag($comment) {
    if (!array_key_exists('language', $comment)
        || $comment['language'] === null) {
        return;
    }

    if (!is_string($comment['language'])
        || normalizeTranslationLanguage($comment['language']) === null) {
        throw new InvalidRequestException(
            "language must be a valid language tag."
        );
    }
}

function checkReplyToValue($comment) {
    if (!array_key_exists('replyTo', $comment)
        || $comment['replyTo'] === null
        || $comment['replyTo'] === '') {
        return;
    }

    $replyTo = $comment['replyTo'];

    if (is_int($replyTo) && $replyTo > 0) {
        return;
    }

    if (is_string($replyTo)
        && preg_match('/^[0-9]+$/D', $replyTo) === 1
        && (int) $replyTo > 0) {
        return;
    }

    throw new InvalidRequestException(
        "replyTo must be a positive integer."
    );
}

function checkNoMailHeaderNewlines($comment, $fieldName) {
    if (!array_key_exists($fieldName, $comment) || $comment[$fieldName] === null) {
        return;
    }

    if (!is_string($comment[$fieldName])) {
        return;
    }

    if (containsMailHeaderNewline($comment[$fieldName])) {
        throw new InvalidRequestException(
            "$fieldName must not contain line breaks."
        );
    }
}

function containsMailHeaderNewline($value): bool {
    return is_string($value)
        && (str_contains($value, "\r") || str_contains($value, "\n"));
}

function checkMaxLength($comment, $fieldName, $maxLength) {
    if (!array_key_exists($fieldName, $comment) || $comment[$fieldName] === null) {
        return;
    }
    if (!is_string($comment[$fieldName])) {
        throw new InvalidRequestException("$fieldName must be a string.");
    }
    if (utf8Length($comment[$fieldName]) > $maxLength) {
        throw new InvalidRequestException("$fieldName value exceeds maximal length of " . $maxLength);
    }
}

function checkExistence($comment, $field) {
    if (!array_key_exists($field, $comment)
        || !is_string($comment[$field])
        || trim($comment[$field]) === '') {
        throw new InvalidRequestException("$field is missing, empty or blank");
    }
}

function utf8Length($value) {
    if (function_exists('mb_strlen')) {
        return mb_strlen($value, 'UTF-8');
    }
    $length = preg_match_all('/./us', $value, $matches);
    if ($length === false) {
        throw new InvalidRequestException("Input must be valid UTF-8.");
    }
    return $length;
}

const SUBJECT_PATH_MAX_LENGTH = 80;

/**
 * At most $maxLength characters (UTF-8 aware); a shortened text ends with "…".
 */
function truncateText(string $text, int $maxLength): string {
    if (utf8Length($text) <= $maxLength) {
        return $text;
    }
    preg_match('/^.{0,' . ($maxLength - 1) . '}/us', $text, $matches);
    return ($matches[0] ?? '') . '…';
}

function sendNotificationToAdminViaMail($comment) {
    $author = $comment['author'];
    $path = $comment["path"];
    $site = $comment["site"];
    $commentUrl = createCommentUrl($comment);
    $message = "Site: $site\n";
    $message .= "Path: $path\n";
    $message .= "URL: $commentUrl\n";
    $message .= "Message: " . $comment["content"] . "\n";
    // path may be 500 characters: shortened so the encoded Subject line stays far below the
    // 998 character limit of RFC 5322. The body above contains the full path and URL.
    $subject = "Comment by $author on " . truncateText($path, SUBJECT_PATH_MAX_LENGTH);
    // The admin may answer the commenter directly. Never use the commenter's address as From:
    // the mail is sent by this server, so a foreign From fails SPF/DMARC.
    $replyTo = normalizeOptionalEmail($comment['email'] ?? null);
    sendMail(E_MAIL_FOR_NOTIFICATIONS, $subject, $message, $author, $replyTo);
}

function sendNotificationToParentAuthorViaMail($new_comment){
    $parentComment = find_parent_author_email($new_comment["replyTo"]);
    if ($parentComment !== null) {
        // rows stored before e-mail validation existed may hold unusable addresses
        $parentEmail = normalizeOptionalEmail($parentComment['email'] ?? null);
        if ($parentEmail === null || !isValidEmailAddress($parentEmail)) {
            error_log("Reply notification skipped: parent comment has no valid e-mail address.");
            return;
        }
        try {
            $translations = readTranslations(
                $new_comment['language'] ?? null
            );
        } catch (Throwable $ex) {
            error_log(
                "Reply notification skipped: "
                . get_class($ex)
                . ": "
                . $ex->getMessage()
            );
            return;
        }

        // author is stored HTML-escaped for the widget; the mail is text/plain
        $parentAuthor = htmlspecialchars_decode($parentComment['author'], ENT_COMPAT);
        $author = $new_comment['author'];
        $unsubscribeUrl = BASE_URL . "unsubscribe.php?commentId=".$parentComment["id"]."&unsubscribeToken=".$parentComment["unsubscribe_token"];
        $commentUrl = createCommentUrl($new_comment);
        $subject = str_replace("{}", $author, $translations['subject']);
        $content = str_replace(
            "{}",
            $parentAuthor,
            $translations['greeting']
        ) . "\n\n";
        $content .= $translations['introduction']."\n\n";
        $content .= $translations['author'].": $author\n";
        $content .= "URL: $commentUrl\n";
        $content .= $translations['message'].":\n";
        $content .= $new_comment["content"] . "\n\n";
        $content .= $translations['unsubscribeDescription']."\n".$unsubscribeUrl;
        // no Reply-To: the reply author's address must not be disclosed to the parent author
        sendMail($parentEmail, $subject, $content, $author);
    }
}

function createCommentUrl($comment): string {
    // data-site may end with "/" while path starts with "/"
    $url = rtrim($comment['site'], '/') . $comment['path'] . "#comment-sidecar";
    return $url;
}

function sendMail($toMail, $subject, $message, $fromName, $replyToEmail = null){
    if (!isValidEmailAddress($toMail)) {
        error_log("Blocked notification mail with an invalid recipient.");
        return;
    }
    foreach ([$fromName, $subject] as $headerValue) {
        if ($headerValue !== null && containsMailHeaderNewline($headerValue)) {
            error_log("Blocked notification mail with an unsafe header value.");
            return;
        }
    }
    if ($replyToEmail !== null && !isValidEmailAddress($replyToEmail)) {
        $replyToEmail = null;
    }

    mail($toMail, encodeMailHeaderText($subject), $message, buildMailHeaders($fromName, $replyToEmail));
}

function buildMailHeaders($fromName, $replyToEmail = null): string {
    $headers = "From: " . formatMailbox($fromName, notificationSenderAddress()) . "\n";
    if ($replyToEmail !== null) {
        $headers .= "Reply-To: {$replyToEmail}\n";
    }
    $headers .= "Mime-Version: 1.0\n";
    $headers .= "Content-Type: text/plain; charset=UTF-8\n";
    $headers .= "Content-Transfer-Encoding: 8bit\n";
    $headers .= "X-Mailer: PHP ".phpversion();
    return $headers;
}

/**
 * Address the notifications are sent from. It should belong to a domain this server may send for (SPF).
 * Falls back to noreply@<host of BASE_URL> for configurations without MAIL_FROM_ADDRESS.
 */
function notificationSenderAddress(): string {
    if (defined('MAIL_FROM_ADDRESS') && isValidEmailAddress(constant('MAIL_FROM_ADDRESS'))) {
        return constant('MAIL_FROM_ADDRESS');
    }
    $host = parse_url(BASE_URL, PHP_URL_HOST);
    if (!is_string($host) || $host === '') {
        $host = 'localhost';
    }
    return 'noreply@' . strtolower($host);
}

/**
 * "Display Name" <address>. The name is user input: quoted when ASCII, an RFC 2047
 * encoded-word otherwise, so characters like , < > " cannot change the address list.
 */
function formatMailbox($displayName, string $address): string {
    $displayName = is_string($displayName) ? trim($displayName) : '';
    if ($displayName === '') {
        return $address;
    }
    if (isPrintableAscii($displayName)) {
        return '"' . addcslashes($displayName, '"\\') . '" <' . $address . '>';
    }
    return encodeMailHeaderText($displayName) . ' <' . $address . '>';
}

/**
 * RFC 2047 "B" encoding for non-ASCII header text (e.g. Korean names or subjects).
 * Splits on character boundaries so each encoded-word stays within 75 characters.
 */
function encodeMailHeaderText(string $text): string {
    if (isPrintableAscii($text)) {
        return $text;
    }
    $characters = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
    if ($characters === false) {
        $characters = str_split($text);
    }
    $words = [];
    $chunk = '';
    foreach ($characters as $character) {
        if ($chunk !== '' && strlen($chunk . $character) > 45) {
            $words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
            $chunk = '';
        }
        $chunk .= $character;
    }
    if ($chunk !== '') {
        $words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
    }
    return implode(' ', $words);
}

function isPrintableAscii(string $value): bool {
    return preg_match('/^[\x20-\x7E]*$/D', $value) === 1;
}

function find_parent_author_email($parentCommentId) {
    $stmt = Database::getConnection()->prepare("SELECT * FROM comments WHERE id = :parent_comment_id AND subscribed = true");
    $stmt->bindParam(':parent_comment_id', $parentCommentId);
    $stmt->execute();
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    return $result === false ? null : $result;
}

class RateLimiter {
    public function cleanUpExpiredRequests() {
        $rateLimitThreshold = max(0, (int) RATE_LIMIT_THRESHOLD_SECONDS);
        $stmt = Database::getConnection()->prepare(
            "DELETE FROM ip_addresses WHERE creation_date < DATE_SUB(NOW(6), INTERVAL $rateLimitThreshold SECOND);"
        );
        $stmt->execute();
    }

    public function reserveRequest() {
        $ipHash = $this->hashRemoteAddress();

        try {
            $stmt = Database::getConnection()->prepare(
                "INSERT INTO ip_addresses (ip_hash) VALUES (:ip_hash);"
            );
            $stmt->bindParam(':ip_hash', $ipHash);
            $stmt->execute();
        } catch (PDOException $ex) {
            if (($ex->errorInfo[1] ?? null) === 1062) {
                throw new InvalidRequestException(
                    "You have exceeded the maximal number of comments within a time frame."
                );
            }
            throw $ex;
        }
    }

    private function hashRemoteAddress(): string {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        if (!is_string($ip) || trim($ip) === '') {
            throw new RuntimeException("REMOTE_ADDR is not available.");
        }

        return hash_hmac('sha256', $ip, RATE_LIMIT_HASH_KEY);
    }

}

class Database {
    private static $db;
    private $connection;

    private function __construct() {
        $this->connection = connect();
    }

    function __destruct() {
        $this->connection = null;
    }

    public static function getConnection() {
        if (self::$db == null) {
            self::$db = new Database();
        }
        return self::$db->connection;
    }
}

main();
