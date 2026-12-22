<?php
declare(strict_types=1);

namespace app\service\content;

use app\exception\BusinessException;

/**
 * 内容中台本地文档纯文本提取（PDF / Word），不依赖外部服务与 Composer 解析包。
 * - docx：ZipArchive 读取 word/document.xml，按段落/换行还原纯文本；
 * - pdf：解析内容流中的 Tj/TJ 文本算子，支持 FlateDecode 压缩流；
 * - doc：二进制兜底按 UTF-16LE / 可打印文本提取。
 * 解析失败或内容为空返回 422/40001（data.fields.file）。
 */
class ContentTextExtractor
{
    public const EXTENSION_ENUM = ['pdf', 'doc', 'docx'];

    public function extract(string $binary, string $extension): string
    {
        $extension = strtolower(trim($extension));
        if (!in_array($extension, self::EXTENSION_ENUM, true)) {
            throw new BusinessException(422, 40002, '文件类型不支持', [
                'fields' => ['file' => ['仅支持 pdf/doc/docx']],
            ]);
        }
        if ($binary === '') {
            $this->fail('文件内容为空');
        }

        $text = match ($extension) {
            'pdf'  => $this->extractPdf($binary),
            'docx' => $this->extractDocx($binary),
            'doc'  => $this->extractDoc($binary),
            default => '',
        };
        $text = $this->normalizeText($text);
        if ($text === '') {
            $this->fail('文件解析失败或未提取到文本');
        }

        return $text;
    }

    public function mediaTypeOf(string $extension): string
    {
        return strtolower(trim($extension)) === 'pdf' ? 'pdf' : 'word';
    }

    private function extractDocx(string $binary): string
    {
        if (!class_exists(\ZipArchive::class)) {
            $this->fail('服务器缺少 ZipArchive 扩展，无法解析 docx');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'content_docx_');
        if ($tmp === false) {
            $this->fail('临时文件创建失败');
        }
        try {
            if (file_put_contents($tmp, $binary) === false) {
                $this->fail('临时文件写入失败');
            }
            $zip = new \ZipArchive();
            if ($zip->open($tmp) !== true) {
                $this->fail('docx 文件无法打开');
            }
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();
            if (!is_string($xml) || $xml === '') {
                $this->fail('docx 缺少 word/document.xml');
            }
            $xml = preg_replace('/<w:tab[^>]*\/>/u', "\t", $xml) ?? $xml;
            $xml = preg_replace('/<w:br[^>]*\/>/u', "\n", $xml) ?? $xml;
            $xml = preg_replace('/<\/w:p>/u', "\n", $xml) ?? $xml;
            $text = strip_tags($xml);

            return html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
        } finally {
            @unlink($tmp);
        }
    }

    private function extractPdf(string $binary): string
    {
        $streams = [];
        if (preg_match_all('/stream\r?\n(.*?)endstream/s', $binary, $matches)) {
            foreach ($matches[1] as $rawStream) {
                $rawStream = (string) preg_replace('/\r?\n$/', '', $rawStream);
                $decoded = $rawStream;
                $unzipped = @gzuncompress($rawStream);
                if ($unzipped === false) {
                    $unzipped = @gzinflate($rawStream);
                }
                if (is_string($unzipped) && $unzipped !== '') {
                    $decoded = $unzipped;
                }
                $streams[] = $decoded;
            }
        }
        if ($streams === []) {
            $streams[] = $binary;
        }

        $parts = [];
        foreach ($streams as $stream) {
            if (preg_match_all('/(\[(?:[^\[\]]|\[[^\]]*\])*\]\s*TJ|(?:\((?:\\\\.|[^\\\\()])*\))\s*Tj)/s', $stream, $ops)) {
                foreach ($ops[0] as $op) {
                    if (preg_match_all('/\((?:\\\\.|[^\\\\()])*\)/s', $op, $literals)) {
                        foreach ($literals[0] as $literal) {
                            $parts[] = $this->decodePdfLiteral($literal);
                        }
                    }
                }
            }
        }

        return implode('', $parts);
    }

    private function decodePdfLiteral(string $literal): string
    {
        $text = substr($literal, 1, -1);
        $text = preg_replace_callback('/\\\\([0-7]{1,3}|.)/s', static function (array $m): string {
            $seq = $m[1];
            if (preg_match('/^[0-7]{1,3}$/', $seq) === 1) {
                return chr(octdec($seq) & 0xFF);
            }

            return match ($seq) {
                'n' => "\n",
                'r' => "\r",
                't' => "\t",
                'b' => "\x08",
                'f' => "\f",
                '(' => '(',
                ')' => ')',
                '\\' => '\\',
                "\n", "\r" => '',
                default => $seq,
            };
        }, $text) ?? $text;
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if (str_starts_with($text, "\xFE\xFF")) {
            $converted = @mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16BE');
            if (is_string($converted)) {
                return $converted;
            }
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            $converted = @mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
            if (is_string($converted)) {
                return $converted;
            }
        }

        return $text;
    }

    private function extractDoc(string $binary): string
    {
        $utf16 = @mb_convert_encoding($binary, 'UTF-8', 'UTF-16LE');
        $text = '';
        if (is_string($utf16) && $utf16 !== '') {
            $text = preg_replace('/[^\x{20}-\x{7E}\x{4E00}-\x{9FFF}\x{3000}-\x{303F}\x{FF00}-\x{FFEF}\n\r\t]+/u', ' ', $utf16) ?? '';
        }
        if (trim($text) === '') {
            $text = preg_replace('/[^\x20-\x7E\n\r\t]+/', ' ', $binary) ?? '';
        }

        return $text;
    }

    private function normalizeText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;

        return trim($text);
    }

    private function fail(string $message): never
    {
        throw new BusinessException(422, 40001, $message, [
            'fields' => ['file' => [$message]],
        ]);
    }
}
