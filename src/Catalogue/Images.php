<?php declare(strict_types=1);

namespace Conciar\Shopware\Catalogue;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use GuzzleHttp\Client;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Media\File\FileLoader;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Product pictures, both ways. */
class Images
{
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    private const MAX_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private readonly Connection $db,
        private readonly MediaService $files,
        private readonly FileLoader $loader,
        private readonly LoggerInterface $logger,
        #[Autowire(service: 'media.repository')] private readonly EntityRepository $media,
        #[Autowire(service: 'product_media.repository')] private readonly EntityRepository $productMedia,
    ) {
    }

    /**
     * The media of Conciar's images, downloaded when they are new. One that fails is left out.
     *
     * @param list<array{id: int, url: string}> $images
     *
     * @return list<string> media ids
     */
    public function fetch(array $images): array
    {
        $ids = [];
        foreach ($images as $image) {
            $id = Uuid::fromStringToHex('conciar-image-' . $image['id'] . '-' . basename((string) parse_url($image['url'], \PHP_URL_PATH)));
            try {
                if (!$this->db->fetchOne('SELECT 1 FROM media WHERE id = ? AND file_name IS NOT NULL', [Uuid::fromHexToBytes($id)])) {
                    $this->download($id, $image);
                }
                $ids[] = $id;
            } catch (\Throwable $e) {
                $this->logger->warning('Conciar image ' . $image['id'] . ' could not be saved: ' . $e->getMessage());
            }
        }

        return $ids;
    }

    private function download(string $id, array $image): void
    {
        $response = (new Client(['timeout' => 30, 'connect_timeout' => 5]))->get($image['url'], ['stream' => true]);
        $bytes = '';
        while (!$response->getBody()->eof()) {
            $bytes .= $response->getBody()->read(65536);
            if (\strlen($bytes) > 2 * self::MAX_BYTES) {
                throw new \RuntimeException('The file is too large.');
            }
        }
        $type = (string) (new \finfo(\FILEINFO_MIME_TYPE))->buffer($bytes);
        if (!isset(self::TYPES[$type])) {
            throw new \RuntimeException("$type is not a picture.");
        }

        $context = Context::createDefaultContext();
        $folder = $this->db->fetchOne("SELECT LOWER(HEX(f.id)) FROM media_folder f INNER JOIN media_default_folder d ON d.id = f.default_folder_id WHERE d.entity = 'product'");
        $context->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($id, $image, $bytes, $type, $folder): void {
            $this->media->upsert([['id' => $id, 'mediaFolderId' => $folder ?: null, 'private' => false]], $context);
            $this->files->saveFile($bytes, self::TYPES[$type], $type, 'conciar-' . $image['id'] . '-' . substr($id, 0, 8), $context, null, $id, false);
        });
    }

    /** Take pictures off a product, and delete them when nothing else uses them. */
    public function detach(string $productId, array $mediaIds, Context $context): void
    {
        if ($mediaIds === []) {
            return;
        }
        $rows = $this->db->fetchFirstColumn(
            'SELECT LOWER(HEX(id)) FROM product_media WHERE product_id = ? AND version_id = ? AND media_id IN (?)',
            [Uuid::fromHexToBytes($productId), Uuid::fromHexToBytes(Defaults::LIVE_VERSION), Uuid::fromHexToBytesList($mediaIds)],
            [2 => ArrayParameterType::BINARY],
        );
        if ($rows) {
            $this->productMedia->delete(array_map(static fn (string $id) => ['id' => $id], $rows), $context);
        }
    }

    /**
     * The pictures of a product here that Conciar can take, cover first.
     *
     * @return list<string> media ids
     */
    public function of(string $productId): array
    {
        return $this->db->fetchFirstColumn(
            'SELECT LOWER(HEX(m.id)) FROM product_media pm
             INNER JOIN product p ON p.id = pm.product_id AND p.version_id = pm.product_version_id
             INNER JOIN media m ON m.id = pm.media_id
             WHERE pm.product_id = ? AND pm.version_id = ? AND m.mime_type IN (?) AND m.file_size <= ? AND m.private = 0
             GROUP BY m.id ORDER BY MAX(pm.id = p.product_media_id) DESC, MIN(pm.position), MIN(pm.created_at) LIMIT 50',
            [Uuid::fromHexToBytes($productId), Uuid::fromHexToBytes(Defaults::LIVE_VERSION), array_keys(self::TYPES), self::MAX_BYTES],
            [2 => ArrayParameterType::STRING],
        );
    }

    /** @return array{0: string, 1: string} contents and a file name */
    public function read(string $mediaId): array
    {
        $type = $this->db->fetchOne('SELECT mime_type FROM media WHERE id = ?', [Uuid::fromHexToBytes($mediaId)]);

        return [
            Context::createDefaultContext()->scope(Context::SYSTEM_SCOPE, fn (Context $context) => $this->loader->loadMediaFile($mediaId, $context)),
            'image.' . (self::TYPES[$type] ?? 'jpg'),
        ];
    }
}
