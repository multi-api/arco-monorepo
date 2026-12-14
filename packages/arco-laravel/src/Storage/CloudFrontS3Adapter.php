<?php declare(strict_types=1);

namespace Multiapi\Arco\Laravel\Storage;

use Illuminate\Filesystem\AwsS3V3Adapter;

/**
 * @internal An s3 disk on a storage served through the CDN: temporaryUrl() returns a CloudFront signed URL under the CDN
 * base. Everything else (writes, url(), temporaryUploadUrl()) is Laravel's s3 disk. A subclass rather than
 * buildTemporaryUrlsUsing(): Laravel's s3 adapter never calls that callback.
 */
final class CloudFrontS3Adapter extends AwsS3V3Adapter
{
    private CloudFrontUrls $urls;
    private string $base;

    public static function from(AwsS3V3Adapter $disk, CloudFrontUrls $urls, string $base): self
    {
        $self = new self($disk->getDriver(), $disk->getAdapter(), $disk->getConfig(), $disk->getClient());
        $self->urls = $urls;
        $self->base = $base;
        return $self;
    }

    /**
     * @param string $path
     * @param \DateTimeInterface $expiration
     * @param array<array-key, mixed> $options
     */
    public function temporaryUrl($path, $expiration, array $options = []): string
    {
        return $this->urls->sign($this->base, $this->prefixer->prefixPath($path), $expiration, $options);
    }
}
