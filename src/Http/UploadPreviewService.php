<?php

declare(strict_types=1);

namespace App\Http;

use App\Import\ImportRunner;
use Closure;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;

final readonly class UploadPreviewService
{
    public function __construct(
        /** @var Closure(): ImportRunner */
        private Closure $runnerFactory,
        private int $maxBytes = 104857600,
        private ?string $directory = null,
    ) {
    }

    public function preview(UploadedFileInterface $upload): int
    {
        $error = $upload->getError();
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new UploadException('Uploaded file exceeds the size limit.', 413);
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new UploadException('The upload could not be received.', 400);
        }
        $size = $upload->getSize();
        if ($size !== null && $size > $this->maxBytes) {
            throw new UploadException('Uploaded file exceeds the size limit.', 413);
        }
        $runner = ($this->runnerFactory)();

        $path = tempnam($this->directory ?? sys_get_temp_dir(), 'sync_upload_');
        if ($path === false) {
            throw new RuntimeException('Could not create temporary upload file.');
        }
        try {
            if (!chmod($path, 0600)) {
                throw new RuntimeException('Could not secure temporary upload file.');
            }
            $target = fopen($path, 'wb');
            if ($target === false) {
                throw new RuntimeException('Could not open temporary upload file.');
            }
            try {
                $source = $upload->getStream();
                $written = 0;
                while (true) {
                    $chunk = $source->read(65536);
                    if ($chunk === '') {
                        if ($source->eof()) {
                            break;
                        }
                        throw new RuntimeException('Could not read uploaded file.');
                    }
                    $written += strlen($chunk);
                    if ($written > $this->maxBytes) {
                        throw new UploadException('Uploaded file exceeds the size limit.', 413);
                    }
                    while ($chunk !== '') {
                        $length = fwrite($target, $chunk);
                        if ($length === false || $length === 0) {
                            throw new RuntimeException('Could not save uploaded file.');
                        }
                        $chunk = substr($chunk, $length);
                    }
                }
            } finally {
                fclose($target);
            }

            return $runner->preview($path, $this->safeFilename($upload->getClientFilename()));
        } finally {
            if (is_file($path) && !unlink($path)) {
                throw new RuntimeException('Could not remove temporary upload file.');
            }
        }
    }

    private function safeFilename(?string $name): string
    {
        if ($name === null || !mb_check_encoding($name, 'UTF-8')) {
            return 'upload.csv';
        }
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name);
        if ($name === null || in_array(trim($name), ['', '.', '..'], true)) {
            return 'upload.csv';
        }
        return mb_strcut(trim($name), 0, 255, 'UTF-8');
    }
}
