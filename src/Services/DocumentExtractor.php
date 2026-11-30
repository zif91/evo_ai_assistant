<?php
namespace EvolutionCMS\AiAssistant\Services;

/** Bounded, local text extraction; uploaded code and embedded objects never execute. */
final class DocumentExtractor
{
    public const MAX_BYTES = 5242880;
    public const MAX_CHARS = 300000;
    public const FORMATS = ['docx','txt','md','csv','json','html','htm'];

    public function extract(string $path, string $name): string
    {
        if (!is_file($path) || filesize($path) > self::MAX_BYTES) throw new \RuntimeException('Максимальный размер файла — 5 МБ.');
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, self::FORMATS, true)) throw new \RuntimeException('Поддерживаются DOCX, TXT, MD, CSV, JSON и HTML. PDF, DOC и сканы пока не поддерживаются.');
        if ($ext === 'docx') return $this->docx($path);
        $text = $this->utf8(file_get_contents($path));
        if (in_array($ext, ['html','htm'], true)) {
            if (!class_exists(\DOMDocument::class)) throw new \RuntimeException('Для HTML требуется расширение PHP DOM.');
            $doc = new \DOMDocument(); $previous = libxml_use_internal_errors(true);
            try {
                $doc->loadHTML('<meta charset="UTF-8">' . $text, LIBXML_NONET | LIBXML_COMPACT);
                $xp = new \DOMXPath($doc);
                foreach ($xp->query('//script|//style|//noscript|//template') as $node) $node->parentNode->removeChild($node);
                $text = $this->walk($doc->documentElement, false);
            } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
        }
        return $this->finish($text);
    }

    public function utf8(string $text): string
    {
        if (str_starts_with($text, "\xFF\xFE") || str_starts_with($text, "\xFE\xFF")) {
            $text = mb_convert_encoding(substr($text, 2), 'UTF-8', str_starts_with($text, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
        } elseif (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1251');
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $text)) throw new \RuntimeException('В файле обнаружены двоичные данные вместо текста.');
        return str_starts_with($text, "\xEF\xBB\xBF") ? substr($text,3) : $text;
    }

    public function finish(string $text): string
    {
        $text = trim(str_replace(["\r\n","\r"], "\n", $text));
        if ($text === '') throw new \RuntimeException('Не удалось извлечь текст. Файл может состоять из изображений.');
        if (mb_strlen($text) > self::MAX_CHARS) throw new \RuntimeException('В документе больше 300 000 символов. Разделите его на части.');
        return $text;
    }

    private function docx(string $path): string
    {
        if (!class_exists(\ZipArchive::class) || !class_exists(\DOMDocument::class)) throw new \RuntimeException('Для DOCX требуются расширения PHP ZIP и DOM.');
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) throw new \RuntimeException('Повреждённый DOCX: архив не открывается.');
        try {
            if ($zip->numFiles > 2000) throw new \RuntimeException('Слишком много объектов в DOCX.');
            $total = 0; $names = [];
            for ($i=0; $i<$zip->numFiles; $i++) {
                $stat = $zip->statIndex($i); $name = $stat['name'];
                $total += $stat['size'];
                if ($total > 26214400 || isset($names[$name]) || preg_match('#(^/|\\\\|(^|/)\.\.(/|$))#', $name)) throw new \RuntimeException('Небезопасная или слишком большая структура DOCX.');
                $names[$name] = true;
            }
            if (!isset($names['word/document.xml'])) throw new \RuntimeException('Файл не содержит документ Word.');
            $parts = ['word/document.xml','word/footnotes.xml','word/endnotes.xml']; $text = '';
            foreach ($parts as $part) {
                if (!isset($names[$part])) continue;
                $stat = $zip->statName($part);
                if ($stat['size'] > 4194304) throw new \RuntimeException('Слишком большой XML внутри DOCX.');
                $xml = $zip->getFromName($part);
                if (!is_string($xml) || preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) throw new \RuntimeException('Недопустимые XML-объявления в DOCX.');
                $previous = libxml_use_internal_errors(true);
                try {
                    $dom = new \DOMDocument();
                    if (!$dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT) || !in_array($dom->documentElement->namespaceURI,
                        ['http://schemas.openxmlformats.org/wordprocessingml/2006/main','http://purl.oclc.org/ooxml/wordprocessingml/main'], true)) throw new \RuntimeException('Повреждённый XML документа Word.');
                    $text .= $this->walk($dom->documentElement, true) . "\n";
                } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
            }
            return $this->finish($text);
        } finally { $zip->close(); }
    }

    private function walk(\DOMNode $node, bool $word, int $depth = 0): string
    {
        if ($depth > 128) throw new \RuntimeException('Слишком глубокая структура документа.');
        if ($node->nodeType === XML_TEXT_NODE) return $word ? '' : $node->nodeValue;
        $tag = $node->localName;
        if ($word && in_array($tag, ['del','instrText','drawing','pict'], true)) return '';
        if ($word && $tag === 't') return $node->textContent;
        if (in_array($tag, ['br','cr'], true)) return "\n";
        if ($word && $tag === 'tab') return "\t";
        $result = '';
        foreach ($node->childNodes as $child) $result .= $this->walk($child, $word, $depth+1);
        if ($word && $tag === 'p') {
            foreach ($node->getElementsByTagNameNS($node->namespaceURI, 'pStyle') as $style) {
                if (preg_match('/^Heading([1-6])$/i', $style->getAttributeNS($node->namespaceURI, 'val'), $m)) $result = str_repeat('#',(int)$m[1]) . ' ' . $result;
            }
        }
        if (in_array($tag, $word ? ['p','tr'] : ['p','div','h1','h2','h3','h4','h5','h6','li','tr','section','article'], true)) $result .= "\n";
        if ($tag === 'tc' || (!$word && in_array($tag,['td','th'],true))) $result .= "\t";
        return $result;
    }
}
