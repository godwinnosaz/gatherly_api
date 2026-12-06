<?php

$mailerBase = defined('APPROOT') ? APPROOT . '/helpers/phpMailer' : dirname(__DIR__) . '/helpers/phpMailer';
if (file_exists($mailerBase . '/PHPMailerAutoload.php')) {
    require_once $mailerBase . '/PHPMailerAutoload.php';
} else {
    if (!class_exists('PHPMailer') && file_exists($mailerBase . '/class.phpmailer.php')) {
        require_once $mailerBase . '/class.phpmailer.php';
    }
    if (!class_exists('SMTP') && file_exists($mailerBase . '/class.smtp.php')) {
        require_once $mailerBase . '/class.smtp.php';
    }
}
if (!class_exists('SMTP') && file_exists($mailerBase . '/class.smtp.php')) {
    require_once $mailerBase . '/class.smtp.php';
}

class EmailService
{
    private $db;
    private $lastError = null;

    public function __construct($db = null)
    {
        $this->db = $db;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public static function personalize(string $template, array $member, string $organizationName = 'Gatherly'): string
    {
        $firstName = trim((string)($member['first_name'] ?? ''));
        $lastName = trim((string)($member['last_name'] ?? ''));
        $fullName = trim($firstName . ' ' . $lastName);
        $email = trim((string)($member['email'] ?? ''));
        $phone = trim((string)($member['phone'] ?? ''));

        $replacements = [
            '{first_name}' => $firstName ?: 'Valued Member',
            '{last_name}' => $lastName ?: '',
            '{full_name}' => $fullName ?: 'Valued Member',
            '{church_name}' => $organizationName,
            '{organization_name}' => $organizationName,
            '{email}' => $email,
            '{phone}' => $phone,
        ];

        return str_ireplace(array_keys($replacements), array_values($replacements), $template);
    }

    public static function buildHtmlEmail(string $subject, string $contentBody, string $organizationName = 'Gatherly'): string
    {
        $escapedOrg = htmlspecialchars($organizationName, ENT_QUOTES, 'UTF-8');
        $escapedSubject = htmlspecialchars($subject, ENT_QUOTES, 'UTF-8');
        
        // Convert plain text newlines to breaks if content isn't already HTML
        $formattedContent = (strpos($contentBody, '<p') !== false || strpos($contentBody, '<div') !== false)
            ? $contentBody
            : nl2br(htmlspecialchars($contentBody, ENT_QUOTES, 'UTF-8'));

        $year = date('Y');

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>{$escapedSubject}</title>
  <style>
    body { margin: 0; padding: 0; background-color: #f8fafc; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1e293b; line-height: 1.6; }
    .wrapper { width: 100%; max-width: 600px; margin: 30px auto; background: #ffffff; border-radius: 16px; overflow: hidden; box-shadow: 0 4px 20px rgba(0,0,0,0.05); border: 1px solid #e2e8f0; }
    .header { background: #0f172a; padding: 32px 30px; text-align: center; }
    .org-badge { display: inline-block; background: rgba(59, 130, 246, 0.2); border: 1px solid rgba(147, 197, 253, 0.3); color: #93c5fd; padding: 4px 14px; border-radius: 9999px; font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.1em; margin-bottom: 12px; }
    .org-title { color: #ffffff; font-size: 22px; font-weight: 800; margin: 0; letter-spacing: -0.02em; }
    .content { padding: 36px 32px; font-size: 15px; color: #334155; }
    .content h2 { margin-top: 0; color: #0f172a; font-size: 18px; font-weight: 700; }
    .footer { background: #f8fafc; padding: 24px 30px; text-align: center; font-size: 12px; color: #64748b; border-top: 1px solid #e2e8f0; }
    .footer p { margin: 4px 0; }
    .gatherly-tag { font-weight: 600; color: #3b82f6; }
  </style>
</head>
<body>
  <div class="wrapper">
    <div class="header">
      <div class="org-badge">{$escapedOrg}</div>
      <h1 class="org-title">{$escapedSubject}</h1>
    </div>
    <div class="content">
      {$formattedContent}
    </div>
    <div class="footer">
      <p>This message was sent to you by <strong>{$escapedOrg}</strong>.</p>
      <p>Powered by <span class="gatherly-tag">Gatherly</span> • Organization Management Platform</p>
      <p>&copy; {$year} {$escapedOrg}. All rights reserved.</p>
    </div>
  </div>
</body>
</html>
HTML;
    }

    public function send(string $toEmail, string $subject, string $bodyHtml, string $organizationName = 'Gatherly', ?string &$errorMsg = null): bool
    {
        $this->lastError = null;
        $errorMsg = null;

        $cleanEmail = trim($toEmail);
        if (!filter_var($cleanEmail, FILTER_VALIDATE_EMAIL)) {
            $this->lastError = "Invalid email address format: '{$cleanEmail}'";
            $errorMsg = $this->lastError;
            error_log("EmailService: " . $this->lastError);
            return false;
        }

        $mail = new PHPMailer();

        try {
            $mail->isSMTP();
            $mail->Host = defined('SMTP_HOST') ? SMTP_HOST : (defined('MAIL_HOST') ? MAIL_HOST : 'localhost');
            $mail->SMTPAuth = true;
            $mail->Username = defined('SMTP_USER') ? SMTP_USER : (defined('MAIL_USERNAME') ? MAIL_USERNAME : '');
            $mail->Password = defined('SMTP_PASS') ? SMTP_PASS : (defined('MAIL_PASSWORD') ? MAIL_PASSWORD : '');
            
            $port = defined('SMTP_PORT') ? (int)SMTP_PORT : (defined('MAIL_PORT') ? (int)MAIL_PORT : 465);
            $mail->Port = $port;
            $mail->SMTPSecure = ($port === 465) ? 'ssl' : 'tls';
            $mail->Timeout = 15;

            // SSL options to ensure reliable handshake
            $mail->SMTPOptions = [
                'ssl' => [
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                    'allow_self_signed' => true,
                ],
            ];

            $fromEmail = defined('SMTP_FROM_EMAIL') ? SMTP_FROM_EMAIL : (defined('MAIL_FROM_EMAIL') ? MAIL_FROM_EMAIL : 'admin@gatherly.com.ng');
            $fromName = !empty($organizationName) ? $organizationName : (defined('SMTP_FROM_NAME') ? SMTP_FROM_NAME : 'Gatherly');

            $mail->setFrom($fromEmail, $fromName);
            $mail->addAddress($cleanEmail);

            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body = $bodyHtml;
            $mail->AltBody = strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "
", $bodyHtml));

            if ($mail->send()) {
                return true;
            }

            $this->lastError = $mail->ErrorInfo ?: 'Unknown mailer error';
            $errorMsg = $this->lastError;
            error_log('EmailService PHPMailer error: ' . $this->lastError);
            return false;
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();
            $errorMsg = $this->lastError;
            error_log('EmailService exception: ' . $e->getMessage());
            return false;
        }
    }

    public function sendCampaign(
        array $recipients,
        string $subjectTemplate,
        string $bodyTemplate,
        string $organizationName = 'Gatherly',
        ?string $tenantId = null,
        ?string $branchId = null,
        ?string $userId = null
    ): array {
        $results = [];
        $sentCount = 0;
        $failedCount = 0;

        foreach ($recipients as $idx => $recipient) {
            if ($idx > 0) {
                // Brief pause to prevent SMTP rate-limiting on shared mail providers
                usleep(250000);
            }
            $memberArray = (array)$recipient;
            $memberId = (string)($memberArray['member_id'] ?? '');
            $memberName = trim(($memberArray['first_name'] ?? '') . ' ' . ($memberArray['last_name'] ?? ''));
            $email = trim((string)($memberArray['email'] ?? ''));

            if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $failedCount++;
                $results[] = [
                    'member_id' => $memberId,
                    'member_name' => $memberName ?: 'Unnamed Member',
                    'email' => $email,
                    'status' => 'failed',
                    'error_message' => empty($email) ? 'No email address on file' : 'Invalid email format'
                ];
                continue;
            }

            $personalizedSubject = self::personalize($subjectTemplate, $memberArray, $organizationName);
            $personalizedBody = self::personalize($bodyTemplate, $memberArray, $organizationName);
            $fullHtml = self::buildHtmlEmail($personalizedSubject, $personalizedBody, $organizationName);

            $itemError = null;
            $isSent = $this->send($email, $personalizedSubject, $fullHtml, $organizationName, $itemError);

            if ($isSent) {
                $sentCount++;
                $results[] = [
                    'member_id' => $memberId,
                    'member_name' => $memberName ?: 'Member',
                    'email' => $email,
                    'status' => 'sent',
                    'error_message' => null
                ];
            } else {
                $failedCount++;
                $results[] = [
                    'member_id' => $memberId,
                    'member_name' => $memberName ?: 'Member',
                    'email' => $email,
                    'status' => 'failed',
                    'error_message' => $itemError ?: ($this->lastError ?: 'Delivery failed via mail server')
                ];
            }
        }

        return [
            'total' => count($recipients),
            'sent' => $sentCount,
            'failed' => $failedCount,
            'results' => $results,
        ];
    }
}
