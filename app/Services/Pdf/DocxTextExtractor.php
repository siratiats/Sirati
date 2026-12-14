<?php

namespace App\Services\Pdf;

use App\Support\Utf8Sanitizer;
use Illuminate\Support\Facades\Log;
use XMLReader;
use ZipArchive;

/**
 * Native DOCX text extractor using PHP's built-in ZipArchive + XMLReader.
 *
 * Extracts body paragraphs, tables, Word Content Controls (w:sdt), simple
 * fields (w:fldSimple), headers, footers, and Word 2010+ text boxes while:
 * - skipping `<mc:Fallback>` subtrees so text boxes are never duplicated 2x,
 * - enforcing an actual uncompressed-byte cap while streaming (zip-bomb safe),
 * - disabling network/entity expansion (XXE safe, no LIBXML_NOENT / LIBXML_PARSEHUGE),
 * - matching XML `localName` so default or custom namespace prefixes work cleanly.
 */
class DocxTextExtractor
{
    private const MAX_ENTRIES = 500;

    private const MAX_UNCOMPRESSED_BYTES = 10 * 1024 * 1024; // 10 MB

    private const MAX_EXTRACTED_CHARS = 50_000;

    public function extract(string $path): ?string
    {
        $realPath = realpath($path);
        if ($realPath === false || ! is_file($realPath) || ! is_readable($realPath)) {
            return null;
        }

        if (! class_exists(ZipArchive::class)) {
            return null;
        }

        $zip = new ZipArchive;
        if ($zip->open($realPath) !== true) {
            return null;
        }

        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                Log::warning('DOCX rejected: too many zip entries', ['entries' => $zip->numFiles]);

                return null;
            }

            if ($zip->locateName('[Content_Types].xml') === false || $zip->locateName('word/document.xml') === false) {
                return null;
            }

            $xmlParts = $this->collectXmlPartNames($zip);
            $totalUncompressed = 0;
            $chunks = [];

            foreach ($xmlParts as $partName) {
                $remainingBudget = self::MAX_UNCOMPRESSED_BYTES - $totalUncompressed;
                if ($remainingBudget <= 0) {
                    Log::warning('DOCX rejected: uncompressed XML exceeds safety cap', ['bytes' => $totalUncompressed]);

                    return null;
                }

                $xml = $this->readBoundedEntry($zip, $partName, $remainingBudget, $totalUncompressed);
                if ($xml === false) {
                    Log::warning('DOCX rejected: entry exceeded uncompressed byte cap', ['part' => $partName]);

                    return null;
                }
                if ($xml === '') {
                    continue;
                }

                $extracted = $this->extractTextFromWordXml($xml);
                if ($extracted !== '') {
                    $chunks[] = $extracted;
                }
            }

            $combined = trim(Utf8Sanitizer::sanitize(implode("\n\n", $chunks)));
            if ($combined === '') {
                return null;
            }

            if (mb_strlen($combined, 'UTF-8') > self::MAX_EXTRACTED_CHARS) {
                $combined = mb_substr($combined, 0, self::MAX_EXTRACTED_CHARS, 'UTF-8');
            }

            return $combined;
        } finally {
            $zip->close();
        }
    }

    /**
     * Streams a ZIP entry while counting actual decompressed bytes (never trusts
     * spoofable ZIP central-directory `size` headers).
     *
     * @return string|false False if the uncompressed stream exceeds [$maxBytes].
     */
    private function readBoundedEntry(ZipArchive $zip, string $partName, int $maxBytes, int &$totalRead): string|false
    {
        $stream = $zip->getStream($partName);
        if (! is_resource($stream)) {
            return '';
        }

        $buffer = '';
        $entryBytes = 0;

        try {
            while (! feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    break;
                }
                $len = strlen($chunk);
                $entryBytes += $len;
                $totalRead += $len;

                if ($entryBytes > $maxBytes || $totalRead > self::MAX_UNCOMPRESSED_BYTES) {
                    return false;
                }

                $buffer .= $chunk;
            }
        } finally {
            fclose($stream);
        }

        return $buffer;
    }

    /**
     * Orders headers first, then main document body, then footers.
     *
     * @return list<string>
     */
    private function collectXmlPartNames(ZipArchive $zip): array
    {
        $headers = [];
        $footers = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (! is_string($name)) {
                continue;
            }
            if (preg_match('#^word/header\d+\.xml$#', $name) === 1) {
                $headers[] = $name;
            } elseif (preg_match('#^word/footer\d+\.xml$#', $name) === 1) {
                $footers[] = $name;
            }
        }

        sort($headers);
        sort($footers);

        return [...$headers, 'word/document.xml', ...$footers];
    }

    /**
     * Streams WordprocessingML XML via XMLReader (XXE-safe: LIBXML_NONET, no LIBXML_NOENT).
     * Uses a `$fallbackDepth` counter to skip `<mc:Fallback>` subtrees without calling
     * `$reader->next()` (which would double-skip sibling nodes), and stacks paragraph
     * buffers for nested `<w:txbxContent>` text boxes.
     */
    private function extractTextFromWordXml(string $xml): string
    {
        $reader = new XMLReader;
        $prevErrors = libxml_use_internal_errors(true);

        try {
            $opened = $reader->XML($xml, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT);
            if (! $opened) {
                return '';
            }

            $lines = [];
            $paragraphStack = [''];
            $fallbackDepth = 0;

            while ($reader->read()) {
                $type = $reader->nodeType;
                $local = $reader->localName;

                // Track <mc:Fallback> depth so AlternateContent text boxes are only read once.
                if ($local === 'Fallback') {
                    if ($type === XMLReader::ELEMENT && ! $reader->isEmptyElement) {
                        $fallbackDepth++;
                    } elseif ($type === XMLReader::END_ELEMENT && $fallbackDepth > 0) {
                        $fallbackDepth--;
                    }

                    continue;
                }

                if ($fallbackDepth > 0) {
                    continue;
                }

                if ($type === XMLReader::ELEMENT) {
                    if ($local === 'p' && ! $reader->isEmptyElement) {
                        $paragraphStack[] = '';
                    } elseif ($local === 't') {
                        $idx = count($paragraphStack) - 1;
                        $paragraphStack[$idx] .= $reader->readString();
                    } elseif ($local === 'tab') {
                        $idx = count($paragraphStack) - 1;
                        $paragraphStack[$idx] .= ' ';
                    } elseif ($local === 'br' || $local === 'cr') {
                        $idx = count($paragraphStack) - 1;
                        $paragraphStack[$idx] .= "\n";
                    }
                } elseif ($type === XMLReader::END_ELEMENT) {
                    if ($local === 'p' && count($paragraphStack) > 1) {
                        $para = (string) array_pop($paragraphStack);
                        $trimmed = trim(preg_replace('/[ \t]+/u', ' ', $para) ?? $para);
                        if ($trimmed !== '') {
                            $lines[] = $trimmed;
                        }
                    } elseif ($local === 'tc') {
                        $idx = count($paragraphStack) - 1;
                        $trimmed = trim($paragraphStack[$idx]);
                        if ($trimmed !== '') {
                            $lines[] = $trimmed;
                            $paragraphStack[$idx] = '';
                        }
                    }
                }
            }

            foreach ($paragraphStack as $leftover) {
                $trimmed = trim($leftover);
                if ($trimmed !== '') {
                    $lines[] = $trimmed;
                }
            }

            return implode("\n", $lines);
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($prevErrors);
        }
    }
}
