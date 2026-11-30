<?php
namespace EvolutionCMS\AiAssistant\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlHandler;

class GoogleDocumentImporter
{
    public function canonicalUrl(string $url): string
    {
        $p = parse_url($url);
        if (!$p || ($p['scheme'] ?? '') !== 'https' || ($p['host'] ?? '') !== 'docs.google.com'
            || isset($p['user']) || isset($p['pass']) || isset($p['port'])
            || !preg_match('#^/document/(?:u/[0-9]+/)?d/([a-zA-Z0-9_-]{10,200})(?:/|$)#', $p['path'] ?? '', $m)
            || $m[1] === 'e') throw new \RuntimeException('Укажите обычную HTTPS-ссылку на документ docs.google.com/document/d/…');
        return 'https://docs.google.com/document/d/' . $m[1] . '/export?format=txt';
    }

    public function import(string $url): array
    {
        $url = $this->canonicalUrl($url);
        $text = $this->fetch($url);
        $extractor = new DocumentExtractor();
        $text = $extractor->finish($extractor->utf8($text));
        $title = trim(explode("\n", $text)[0]);
        return ['name' => 'Google Docs — ' . mb_substr($title,0,100), 'text' => $text];
    }

    public function allowedDownloadUrl(string $url): bool
    {
        $p = parse_url($url); $host = strtolower($p['host'] ?? '');
        return $p && ($p['scheme'] ?? '') === 'https' && !isset($p['user']) && !isset($p['pass']) && !isset($p['port'])
            && ($host === 'docs.google.com' || str_ends_with($host, '.googleusercontent.com'));
    }

    protected function fetch(string $url): string
    {
        if (!extension_loaded('curl')) throw new \RuntimeException('Для импорта Google Docs требуется PHP cURL.');
        $deadline = microtime(true) + 20;
        for ($redirect=0; $redirect<4; $redirect++) {
            if (!$this->allowedDownloadUrl($url)) throw new \RuntimeException('Документ требует входа или перенаправляет за пределы Google Docs. Скачайте DOCX и загрузите его.');
            $host = parse_url($url, PHP_URL_HOST);
            $records = dns_get_record($host, DNS_A); $ip = $records[0]['ip'] ?? '';
            if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)) throw new \RuntimeException('Не удалось безопасно подключиться к Google Docs.');
            $left = $deadline - microtime(true); if ($left <= 0) throw new \RuntimeException('Google Docs не ответил за 20 секунд.');
            try {
                $client = new Client(['handler'=>new CurlHandler()]);
                $response = $client->get($url, ['allow_redirects'=>false,'http_errors'=>false,'timeout'=>$left,'connect_timeout'=>min(5,$left),
                    'decode_content'=>false,'headers'=>['Accept'=>'text/plain','Accept-Encoding'=>'identity'],
                    'curl'=>[CURLOPT_RESOLVE=>[$host.':443:'.$ip]],
                    'on_headers'=>static function ($r) { if ((int)$r->getHeaderLine('Content-Length') > DocumentExtractor::MAX_BYTES) throw new \RuntimeException('Document too large'); },
                    'progress'=>static function ($total,$downloaded) { if ($downloaded > DocumentExtractor::MAX_BYTES) throw new \RuntimeException('Document too large'); }]);
            } catch (\Throwable $e) { throw new \RuntimeException('Не удалось скачать Google Docs. Проверьте общий доступ и размер документа.'); }
            if (in_array($response->getStatusCode(),[301,302,303,307,308],true)) {
                $next = $response->getHeaderLine('Location');
                $url = (string) \GuzzleHttp\Psr7\UriResolver::resolve(new \GuzzleHttp\Psr7\Uri($url),new \GuzzleHttp\Psr7\Uri($next));
                continue;
            }
            if ($response->getStatusCode() !== 200 || !str_starts_with(strtolower($response->getHeaderLine('Content-Type')),'text/plain')
                || $response->getHeaderLine('Content-Encoding') !== '') throw new \RuntimeException('Нет доступа к тексту Google Docs. Разрешите просмотр по ссылке или загрузите скачанный DOCX.');
            $body = (string)$response->getBody();
            if (strlen($body)>DocumentExtractor::MAX_BYTES) throw new \RuntimeException('Максимальный размер документа — 5 МБ.');
            return $body;
        }
        throw new \RuntimeException('Слишком много перенаправлений Google Docs.');
    }
}
