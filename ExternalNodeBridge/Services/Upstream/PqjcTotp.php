<?php

namespace Plugin\ExternalNodeBridge\Services\Upstream;

/** 赔钱机场的验证器参数固定为 SHA-1、30 秒、六位数字。 */
final class PqjcTotp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private function __construct(#[\SensitiveParameter] private string $secret, #[\SensitiveParameter] private string $key)
    {
    }

    /** 接受手动设置密钥，允许分组、大小写和可选的 RFC 4648 填充。 */
    public static function parse(#[\SensitiveParameter] mixed $input): ?self
    {
        if (!is_string($input) || strlen($input) > 256) {
            return null;
        }
        $text = strtoupper(str_replace([' ', '-', "\t"], '', $input));
        if (!preg_match('/^([A-Z2-7]{16,128})(={0,6})$/D', $text, $parts)) {
            return null;
        }
        $secret = $parts[1];
        if ($parts[2] !== '' && strlen($text) % 8 !== 0) {
            return null;
        }
        $key = '';
        $bits = $buffer = 0;
        foreach (str_split($secret) as $symbol) {
            $buffer = ($buffer << 5) | strpos(self::ALPHABET, $symbol);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $key .= chr($buffer >> $bits);
                $buffer &= (1 << $bits) - 1;
            }
        }
        // 拒绝多余的字符和非零尾位，避免把抄错的密钥静默截短。
        return $bits < 5 && $buffer === 0 ? new self($secret, $key) : null;
    }

    public function secret(): string
    {
        return $this->secret;
    }

    /** RFC 6238 / RFC 4226，按请求发出时的 Unix 时间生成。 */
    public function code(int $timestamp): string
    {
        $digest = hash_hmac('sha1', pack('J', intdiv($timestamp, 30)), $this->key, true);
        $offset = ord($digest[19]) & 0x0f;
        $value = unpack('N', $digest, $offset)[1] & 0x7fffffff;
        return sprintf('%06d', $value % 1000000);
    }
}
