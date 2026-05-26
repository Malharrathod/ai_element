<?php

declare(strict_types=1);

namespace Malhar\AiElement\Service;

use TYPO3\CMS\Core\Http\RequestFactory;

final class CssAssetLocalizer
{
    private const TARGET_EXTENSION_KEY = 'ai_element_sitepackage';
    private const MAX_DOWNLOAD_BYTES = 5 * 1024 * 1024;
    private const ALLOWED_EXTENSIONS = ['png', 'jpg', 'jpeg', 'webp', 'svg', 'gif', 'avif'];
    private const CONTENT_TYPE_TO_EXTENSION = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        'image/svg+xml' => 'svg',
        'image/gif' => 'gif',
        'image/avif' => 'avif',
    ];

    public function __construct(
        private readonly RequestFactory $requestFactory
    ) {}

    /**
     * @return array{
     *   css:string,
     *   downloaded:array<int, array{url:string,localPath:string}>,
     *   failed:array<int, array{url:string,reason:string}>,
     *   skipped:array<int, array{url:string,reason:string}>
     * }
     */
    public function localizeExternalUrls(string $css, string $identifier, string $basePath): array
    {
        if (trim($css) === '') {
            return [
                'css' => $css,
                'downloaded' => [],
                'failed' => [],
                'skipped' => [],
            ];
        }

        preg_match_all('/url\(\s*([\'"]?)(https?:\/\/[^)\'"\s]+)\1\s*\)/i', $css, $matches);
        $urls = array_values(array_unique((array)($matches[2] ?? [])));
        if ($urls === []) {
            return [
                'css' => $css,
                'downloaded' => [],
                'failed' => [],
                'skipped' => [],
            ];
        }

        $downloaded = [];
        $failed = [];
        $skipped = [];
        $rewrittenCss = $css;

        foreach ($urls as $url) {
            if (!$this->isAllowedImageUrl($url)) {
                $skipped[] = [
                    'url' => $url,
                    'reason' => 'non_image_url',
                ];
                continue;
            }

            $localPath = $this->downloadAndStore($url, $identifier, $basePath);
            if ($localPath === null) {
                $failed[] = [
                    'url' => $url,
                    'reason' => 'download_failed',
                ];
                continue;
            }

            $rewrittenCss = str_replace($url, $localPath, $rewrittenCss);
            $downloaded[] = [
                'url' => $url,
                'localPath' => $localPath,
            ];
        }

        return [
            'css' => $rewrittenCss,
            'downloaded' => $downloaded,
            'failed' => $failed,
            'skipped' => $skipped,
        ];
    }

    private function isAllowedImageUrl(string $url): bool
    {
        $path = (string)parse_url($url, PHP_URL_PATH);
        if ($path === '') {
            return false;
        }

        $extension = strtolower((string)pathinfo($path, PATHINFO_EXTENSION));
        return $extension !== '' && in_array($extension, self::ALLOWED_EXTENSIONS, true);
    }

    private function downloadAndStore(string $url, string $identifier, string $basePath): ?string
    {
        try {
            $response = $this->requestFactory->request($url, 'GET', [
                'allow_redirects' => true,
                'timeout' => 10,
                'headers' => [
                    'User-Agent' => 'ai_element/1.0',
                ],
            ]);
        } catch (\Throwable) {
            return null;
        }

        if ($response->getStatusCode() >= 400) {
            return null;
        }

        $contentTypeHeader = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'))[0] ?? ''));
        if (!str_starts_with($contentTypeHeader, 'image/')) {
            return null;
        }

        $body = (string)$response->getBody();
        if ($body === '' || strlen($body) > self::MAX_DOWNLOAD_BYTES) {
            return null;
        }

        $extension = $this->resolveExtension($url, $contentTypeHeader);
        if ($extension === null) {
            return null;
        }

        $assetsRelativeDir = 'Resources/Public/Assets/' . $identifier;
        $assetsAbsoluteDir = rtrim($basePath, '/') . '/' . $assetsRelativeDir;
        if (!is_dir($assetsAbsoluteDir) && !mkdir($assetsAbsoluteDir, 0775, true) && !is_dir($assetsAbsoluteDir)) {
            return null;
        }

        $fileName = substr(sha1($url), 0, 16) . '.' . $extension;
        $absoluteFilePath = $assetsAbsoluteDir . '/' . $fileName;
        if (!is_file($absoluteFilePath) && file_put_contents($absoluteFilePath, $body) === false) {
            return null;
        }

        return 'EXT:' . self::TARGET_EXTENSION_KEY . '/' . $assetsRelativeDir . '/' . $fileName;
    }

    private function resolveExtension(string $url, string $contentType): ?string
    {
        $fromContentType = self::CONTENT_TYPE_TO_EXTENSION[$contentType] ?? null;
        if (is_string($fromContentType) && $fromContentType !== '') {
            return $fromContentType;
        }

        $path = (string)parse_url($url, PHP_URL_PATH);
        $fromUrl = strtolower((string)pathinfo($path, PATHINFO_EXTENSION));
        if ($fromUrl !== '' && in_array($fromUrl, self::ALLOWED_EXTENSIONS, true)) {
            return $fromUrl;
        }

        return null;
    }
}

