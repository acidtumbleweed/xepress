<?php

namespace Xepress\Tests;

use Xepress\Config;
use Xepress\Console\Commands;
use Xepress\Content\Images;
use Xepress\Repository\UserRepository;
use Xepress\Security\Roles;
use Xepress\Storage\Quota;

/**
 * Thumbnails and optimising: large images get smaller copies (thumb, medium) that the site uses through srcset, the
 * library can re-save images lighter (another format, quality, width) without breaking links to them, and the
 * copies come and go with their image.
 */
final class ImagesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!Images::CanRead('image/jpeg') || !Images::CanWrite('jpeg'))
            $this->markTestSkipped('GD with JPEG support is needed.');
        $this->Install();
    }

    private function Config(): Config
    {
        return new Config(dirname(__DIR__), require "$this->storage/config.php", $this->storage, true);
    }

    /** A photo-like JPEG (noise does not compress, so every smaller copy really is smaller). */
    private static function Photo(int $width, int $height, int $quality = 95): string
    {
        $image = imagecreatetruecolor($width, $height);
        mt_srand(7);
        for ($y = 0; $y < $height; $y += 4)
            for ($x = 0; $x < $width; $x += 4)
                imagefilledrectangle($image, $x, $y, $x + 3, $y + 3, imagecolorallocate($image, mt_rand(0, 255), intdiv($x * 255, $width), intdiv($y * 255, $height)));
        ob_start();
        imagejpeg($image, null, $quality);
        return ob_get_clean();
    }

    private function Row(string $like): array
    {
        return $this->Database()->One('SELECT * FROM media WHERE original_name LIKE ?', [$like]);
    }

    public function testLargeImagesGetSmallerCopies(): void
    {
        $this->Upload(['big.jpg' => self::Photo(2400, 1200), 'small.png' => self::Png(300, 200)]);
        $big = $this->Row('big%');
        $variants = json_decode((string)$big['variants'], true);
        $this->assertSame(['thumb', 'medium'], array_keys($variants));
        $this->assertSame(480, $variants['thumb']['width']);
        $this->assertSame(240, $variants['thumb']['height']);
        $this->assertSame(1600, $variants['medium']['width']);
        foreach ($variants as $variant)
        {
            $this->assertFileExists("$this->storage/uploads/{$variant['path']}");
            $this->assertLessThan((int)$big['size'], $variant['size']);
        }
        $this->assertNull($this->Row('small%')['variants'], 'small images need none');

        // The library lists the thumbnail; the site's card and article use them.
        $files = json_decode($this->Get('/admin/media', ['format' => 'json'])->body, true)['files'];
        $listed = array_values(array_filter($files, fn($f) => str_starts_with($f['name'], 'big')))[0];
        $this->assertStringEndsWith($variants['thumb']['path'], $listed['thumb']);
        $this->assertStringContainsString(' 480w', $listed['srcset']);
        $this->assertStringContainsString(' 2400w', $listed['srcset']);

        $this->Write('With a photo', '<p>Look:</p><img src="/site/uploads/' . $big['path'] . '" alt="a photo"><img src="https://example.com/x.jpg" alt="elsewhere">', 'publish', ['cover_id' => (string)$big['id']]);
        $home = $this->Get('/')->body;
        $this->assertStringContainsString('src="/site/uploads/' . $variants['thumb']['path'] . '"', $home);
        $article = $this->Get('/article/with-a-photo')->body;
        $this->assertMatchesRegularExpression('#<img src="/site/uploads/' . preg_quote($big['path'], '#') . '" alt="a photo" srcset="[^"]*-thumb\.\w+ 480w, [^"]*-medium\.\w+ 1600w, [^"]*big-[0-9a-f]{6}\.jpg 2400w" sizes="[^"]+" loading="lazy" decoding="async" />#', $article);
        $this->assertStringContainsString('<img src="https://example.com/x.jpg" alt="elsewhere" loading="lazy" decoding="async" />', $article);
        // The stored text never changes.
        $this->assertStringNotContainsString('srcset', (string)$this->Database()->Value('SELECT body_html FROM articles'));
    }

    public function testCopiesGoWithTheirImage(): void
    {
        $this->Upload(['big.jpg' => self::Photo(1200, 900)]);
        $row = $this->Row('big%');
        $paths = Images::Paths($row['variants']);
        $this->assertCount(1, $paths, 'only a thumb: it\'s under the medium size');
        $this->Post('/admin/media/delete', ['ids' => [(int)$row['id']]]);
        $this->assertFileExists("$this->storage/uploads/$paths[0]", 'the bin keeps them');
        $this->Post('/admin/media/purge', ['all' => '1']);
        $this->assertFileDoesNotExist("$this->storage/uploads/$paths[0]");
        $this->assertFileDoesNotExist("$this->storage/uploads/{$row['path']}");
        $this->assertSame(0, Quota::Count("$this->storage/uploads"));
    }

    public function testTheQuotaCountsTheCopies(): void
    {
        $photo = self::Photo(2000, 1000);
        Quota::SetLimit($this->Config(), strlen($photo) + 2_000);
        $this->Boot();
        $answer = json_decode($this->Upload(['big.jpg' => $photo], ['format' => 'json'])->body, true);
        $this->assertTrue($answer['ok'], 'the image itself fits');
        $this->assertNull($this->Row('big%')['variants'], 'its copies don\'t, so it has none');
        $this->assertSame(strlen($photo), (new Quota($this->Config()))->Used(true));
    }

    public function testOptimise(): void
    {
        $this->Upload(['photo.jpg' => self::Photo(2400, 1200)]);
        $row = $this->Row('photo%');
        $id = (int)$row['id'];
        $this->Write('Uses it', '<p><img src="/site/uploads/' . $row['path'] . '" alt=""></p>');

        // To WebP, at most 1280 wide: a new file name, and the article follows it.
        $this->Post('/admin/media/optimise', ['ids' => [$id], 'format' => 'webp', 'quality' => '70', 'max' => '1280']);
        $this->assertStringContainsString('Optimised 1 image', $this->session->TakeFlash()['text']);
        $after = $this->Row('photo%');
        $this->assertSame('image/webp', $after['mime']);
        $this->assertStringEndsWith('.webp', $after['path']);
        $this->assertSame(1280, (int)$after['width']);
        $this->assertSame(640, (int)$after['height']);
        $this->assertLessThan((int)$row['size'], (int)$after['size']);
        $this->assertFileDoesNotExist("$this->storage/uploads/{$row['path']}");
        $this->assertFileExists("$this->storage/uploads/{$after['path']}");
        $body = (string)$this->Database()->Value('SELECT body_html FROM articles');
        $this->assertStringContainsString('/site/uploads/' . $after['path'], $body);
        $this->assertStringNotContainsString($row['path'], $body);
        $this->assertSame(['thumb'], array_keys(json_decode((string)$after['variants'], true)), 'copies made again for the new size');
        $left = array_map(fn($f) => substr($f, strlen("$this->storage/uploads/")), glob("$this->storage/uploads/*/*/photo-*"));
        sort($left);
        $expected = [$after['path'], ...Images::Paths($after['variants'])];
        sort($expected);
        $this->assertSame($expected, $left, 'the old file and copies are gone');
        $this->assertSame(Quota::Count("$this->storage/uploads"), (new Quota($this->Config()))->Used(), 'the count follows');

        // Again with the same settings: nothing to gain.
        $this->Post('/admin/media/optimise', ['ids' => [$id], 'format' => 'keep', 'quality' => '95', 'max' => '0']);
        $this->assertStringContainsString('Nothing got smaller', $this->session->TakeFlash()['text']);
        $this->assertSame($after['path'], $this->Row('photo%')['path']);
    }

    public function testAuthorsOptimiseOnlyTheirOwn(): void
    {
        $this->Upload(['owners.jpg' => self::Photo(1000, 500)]);
        $row = $this->Row('owners%');
        (new UserRepository($this->Database()))->Create('Au Thor', 'author@example.com', 'a-long-enough-password', Roles::AUTHOR);
        $this->Post('/signout');
        $this->Post('/signin', ['email' => 'author@example.com', 'password' => 'a-long-enough-password']);
        $this->Post('/admin/media/optimise', ['ids' => [(int)$row['id']], 'format' => 'webp', 'quality' => '50', 'max' => '0']);
        $this->assertSame($row['path'], $this->Row('owners%')['path']);
        $this->assertSame($row['size'], $this->Row('owners%')['size']);
    }

    public function testOptimiseNewUploads(): void
    {
        $this->Post('/admin/settings', ['title' => 'Test Site', 'tagline' => '', 'per_page' => '10', 'registration' => 'closed',
            'optimise_on' => '1', 'optimise_format' => 'webp', 'optimise_quality' => '75', 'optimise_max' => '1600']);
        $this->assertSame(['format' => 'webp', 'quality' => 75, 'max' => 1600], json_decode((string)$this->Database()->Value("SELECT value FROM settings WHERE name = 'media.optimise'"), true));
        $this->assertStringContainsString('name="optimise_on" value="1" checked', $this->Get('/admin/settings')->body);
        $this->Boot();

        $this->Upload(['new.jpg' => self::Photo(2400, 1200)]);
        $row = $this->Row('new%');
        $this->assertSame('image/webp', $row['mime']);
        $this->assertSame(1600, (int)$row['width']);
        $this->assertSame(['thumb'], array_keys(json_decode((string)$row['variants'], true)));
        $this->assertCount(2, glob("$this->storage/uploads/*/*/new-*"), 'the image and its thumb; no leftover JPEG');
    }

    public function testTheCommandMakesMissingCopies(): void
    {
        $this->Upload(['old.jpg' => self::Photo(2000, 1000)]);
        $row = $this->Row('old%');
        foreach (Images::Paths($row['variants']) as $path)
            unlink("$this->storage/uploads/$path");
        $this->Database()->Run('UPDATE media SET variants = NULL');

        $lines = [];
        $this->assertSame(0, (new Commands($this->Config()))->Run('media thumbnails', [], function (string $l) use (&$lines) { $lines[] = $l; }));
        $this->assertStringContainsString('1', implode("\n", $lines));
        $paths = Images::Paths($this->Row('old%')['variants']);
        $this->assertCount(2, $paths);
        foreach ($paths as $path)
            $this->assertFileExists("$this->storage/uploads/$path");
    }
}
