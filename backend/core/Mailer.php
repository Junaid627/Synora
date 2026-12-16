<?php
declare(strict_types=1);

/** Sends email. MAIL_DRIVER=log writes to storage/logs/mail.log (local testing); smtp sends for real. */
final class Mailer
{
    public static function send(string $to, string $subject, string $html): bool
    {
        $driver = Env::get('MAIL_DRIVER', 'log');
        if ($driver === 'smtp') {
            try {
                self::smtp($to, $subject, $html);
                return true;
            } catch (Throwable $e) {
                Logger::error($e);
                return false;
            }
        }
        $dir = BASE_PATH . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $text = trim(html_entity_decode(strip_tags(preg_replace('#<a [^>]*href="([^"]+)"[^>]*>.*?</a>#is', '$1', $html))));
        @file_put_contents($dir . '/mail.log', "---- " . gmdate('c') . " ----\nTo: $to\nSubject: $subject\n\n$text\n\n", FILE_APPEND | LOCK_EX);
        return true;
    }

    private static function smtp(string $to, string $subject, string $html): void
    {
        $host = Env::get('SMTP_HOST');
        if (!$host) {
            throw new RuntimeException('SMTP_HOST is not configured');
        }
        $port = (int)Env::get('SMTP_PORT', '587');
        $enc = Env::get('SMTP_ENCRYPTION', 'tls');
        $from = Env::get('MAIL_FROM', 'no-reply@localhost');
        $fromName = Env::get('MAIL_FROM_NAME', 'Synora');
        $fp = @stream_socket_client(($enc === 'ssl' ? 'ssl://' : 'tcp://') . "$host:$port", $errno, $errstr, 12);
        if (!$fp) {
            throw new RuntimeException("SMTP connect failed: $errstr");
        }
        stream_set_timeout($fp, 12);
        $read = static function () use ($fp): string {
            $out = '';
            while (($line = fgets($fp, 515)) !== false) {
                $out .= $line;
                if (isset($line[3]) && $line[3] === ' ') {
                    break;
                }
            }
            return $out;
        };
        $cmd = static function (string $c, string $expect) use ($fp, $read): string {
            if ($c !== '') {
                fwrite($fp, $c . "\r\n");
            }
            $r = $read();
            if (strncmp($r, $expect, 3) !== 0) {
                throw new RuntimeException('SMTP error: ' . trim($r));
            }
            return $r;
        };
        $cmd('', '220');
        $cmd('EHLO aurevo', '250');
        if ($enc === 'tls') {
            $cmd('STARTTLS', '220');
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('SMTP STARTTLS failed');
            }
            $cmd('EHLO aurevo', '250');
        }
        $user = Env::get('SMTP_USER');
        if ($user) {
            $cmd('AUTH LOGIN', '334');
            $cmd(base64_encode($user), '334');
            $cmd(base64_encode((string)Env::get('SMTP_PASS', '')), '235');
        }
        $cmd("MAIL FROM:<$from>", '250');
        $cmd("RCPT TO:<$to>", '250');
        $cmd('DATA', '354');
        $headers = "From: =?UTF-8?B?" . base64_encode($fromName) . "?= <$from>\r\nTo: <$to>\r\n"
            . "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\nDate: " . gmdate('r') . "\r\n"
            . "Message-ID: <" . bin2hex(random_bytes(8)) . "@aurevo>\r\nMIME-Version: 1.0\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n";
        $body = chunk_split(base64_encode($html));
        fwrite($fp, $headers . $body . "\r\n.\r\n");
        $cmd('', '250');
        $cmd('QUIT', '221');
        fclose($fp);
    }
}
