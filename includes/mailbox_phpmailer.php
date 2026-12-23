<?php
/**
 * mailbox_phpmailer.php — PHPMailer for mbx_compose() (mailbox_service.php); require it after PHPMailer.php.
 *
 * PHPMailer Q-encodes every custom header longer than 47 characters with mail() (982 over SMTP), also
 * In-Reply-To / References, where encoded words are not allowed (RFC 2047 §5): clients then may not attach the
 * reply to its conversation (23 Dec 2026). Here a value made only of Message-IDs goes out as it is, one ID per
 * line. Kept out of the bundled PHPMailer, so an update does not undo it.
 */
class MbxPHPMailer extends PHPMailer\PHPMailer\PHPMailer
{
    /** Longest Message-ID kept: 998 characters per line (RFC 5322) less "In-Reply-To: ". */
    const MAX_MSGID = 985;

    public function encodeHeader($str, $position = 'text')
    {
        // Printable ASCII only; "phrase" (display names) always goes to PHPMailer.
        if (strtolower($position) !== 'text'
            || !preg_match('/^<[!-;=?-~]+@[!-;=?-~]+>(\s+<[!-;=?-~]+@[!-;=?-~]+>)*$/D', (string)$str)) {
            return parent::encodeHeader($str, $position);
        }
        $ids = array_filter(preg_split('/\s+/', $str), function ($id) { return strlen($id) <= self::MAX_MSGID; });
        return implode(static::$LE . ' ', $ids);
    }
}
