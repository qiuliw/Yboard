<?php

namespace Plugin\ClientBootstrap\Controllers;

use App\Http\Controllers\Controller;
use App\Support\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use ZipArchive;

class ClientPackageController extends Controller
{
    private const MAX_SIZE = 256 * 1024 * 1024;
    private const CHUNK_SIZE = 1024 * 1024;
    private const PACKAGES = [
        'macos_arm64' => ['label' => 'macOS Apple 芯片', 'suffix' => 'macos-arm64', 'extensions' => ['dmg']],
        'macos' => ['label' => 'macOS Intel', 'suffix' => 'macos-x64', 'extensions' => ['dmg']],
        'windows' => ['label' => 'Windows x64', 'suffix' => 'windows-x64', 'extensions' => ['zip', 'exe']],
        'windows_arm64' => ['label' => 'Windows ARM64', 'suffix' => 'windows-arm64', 'extensions' => ['zip', 'exe']],
        'android' => ['label' => 'Android ARM64', 'suffix' => 'android-arm64', 'extensions' => ['apk']],
    ];

    public function index()
    {
        $packages = [];
        foreach (self::PACKAGES as $platform => $type) {
            $packages[] = [
                'platform' => $platform, 'label' => $type['label'], 'extensions' => $type['extensions'],
                'version' => admin_setting($platform . '_version', ''),
                'url' => admin_setting($platform . '_download_url', ''),
            ];
        }
        return $this->success(['packages' => $packages, 'notes' => admin_setting('client_release_notes', '')])
            ->header('Cache-Control', 'private, no-store');
    }

    public function start(Request $request)
    {
        $meta = $request->validate([
            'platform' => ['required', Rule::in(array_keys(self::PACKAGES))],
            'version' => ['required', 'regex:/^\d{1,4}\.\d{1,4}\.\d{1,4}$/D'],
            'extension' => ['required', 'string', 'max:3'],
            'size' => ['required', 'integer', 'min:1', 'max:' . self::MAX_SIZE],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        abort_unless(in_array($meta['extension'], self::PACKAGES[$meta['platform']]['extensions'], true), 422, '安装包格式与平台不符');
        $id = (string) Str::uuid();
        $dir = $this->root() . '/staging/' . $id;
        File::ensureDirectoryExists($dir, 0750, true);
        $meta['owner'] = (int) Auth::guard('sanctum')->id();
        $meta['size'] = (int) $meta['size'];
        File::put($dir . '/metadata.json', json_encode($meta, JSON_THROW_ON_ERROR));
        File::put($dir . '/package', '');
        return $this->success(['id' => $id, 'chunkSize' => self::CHUNK_SIZE]);
    }

    public function append(Request $request, string $id)
    {
        $input = validator($request->query(), ['offset' => ['required', 'integer', 'min:0']])->validate();
        $bytes = $request->getContent();
        abort_if($bytes === '' || strlen($bytes) > self::CHUNK_SIZE, 422, '分片大小无效');

        return $this->withPackage($id, function ($file, string $path, array $meta) use ($input, $bytes) {
            $size = fstat($file)['size'];
            abort_if($size !== (int) $input['offset'], 409, '文件上传位置已变化，请重新上传');
            abort_if($size + strlen($bytes) > $meta['size'], 422, '分片超出文件大小');
            fseek($file, 0, SEEK_END);
            if (fwrite($file, $bytes) !== strlen($bytes) || !fflush($file)) {
                ftruncate($file, $size);
                abort(507, '无法写入安装包');
            }
            return $this->success(['offset' => $size + strlen($bytes)]);
        });
    }

    public function publish(string $id)
    {
        return $this->withPackage($id, function ($file, string $path, array $meta) use ($id) {
            abort_if(fstat($file)['size'] !== $meta['size'], 409, '安装包尚未上传完成');
            $type = self::PACKAGES[$meta['platform']];
            $this->validatePackage($file, $path, $meta['extension']);
            $name = "mili-{$meta['version']}-{$type['suffix']}.{$meta['extension']}";
            $published = $this->root() . '/published/' . $id;
            File::ensureDirectoryExists($published, 0755, true);
            abort_unless(rename($path, $published . '/' . $name), 507, '无法保存安装包');

            $url = '/client-downloads/' . $id . '/' . $name;
            try {
                DB::transaction(function () use ($meta, $url) {
                    $settings = [
                        $meta['platform'] . '_version' => $meta['version'],
                        $meta['platform'] . '_download_url' => $url,
                    ];
                    if (array_key_exists('notes', $meta)) {
                        $settings['client_release_notes'] = $meta['notes'] ?? '';
                    }
                    admin_setting($settings);
                });
            } catch (\Throwable $error) {
                rename($published . '/' . $name, $path);
                throw $error;
            }
            Cache::store('redis')->forget(Setting::CACHE_KEY);
            File::deleteDirectory(dirname($path));

            return $this->success(['version' => $meta['version'], 'url' => $url]);
        });
    }

    public function discard(string $id)
    {
        return $this->withPackage($id, function ($file, string $path) {
            File::deleteDirectory(dirname($path));
            return $this->success(true);
        });
    }

    public function download(string $id, string $name)
    {
        $path = $this->root() . '/published/' . $id . '/' . $name;
        abort_unless(is_file($path), 404);
        return response()->download($path, $name, [
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function withPackage(string $id, callable $action)
    {
        $dir = $this->root() . '/staging/' . $id;
        abort_unless(is_file($dir . '/metadata.json'), 404);
        $meta = json_decode(File::get($dir . '/metadata.json'), true, flags: JSON_THROW_ON_ERROR);
        abort_unless((int) Auth::guard('sanctum')->id() === $meta['owner'], 404);
        $path = $dir . '/package';
        $file = @fopen($path, 'r+b');
        abort_if($file === false, 404);
        try {
            abort_unless(flock($file, LOCK_EX) && is_file($path), 409);
            return $action($file, $path, $meta);
        } finally {
            fclose($file);
        }
    }

    private function validatePackage($file, string $path, string $extension): void
    {
        if ($extension === 'dmg') {
            abort_unless(fseek($file, -512, SEEK_END) === 0 && fread($file, 4) === 'koly', 422, '请选择有效的 DMG 安装包');
            return;
        }
        if ($extension === 'exe') {
            abort_unless(fstat($file)['size'] >= 68 && fread($file, 2) === 'MZ'
                && fseek($file, 60) === 0, 422, '请选择有效的 EXE 安装包');
            $offset = unpack('V', fread($file, 4))[1];
            abort_unless(fseek($file, $offset) === 0 && fread($file, 4) === "PE\x00\x00", 422, '请选择有效的 EXE 安装包');
            return;
        }
        $archive = new ZipArchive();
        abort_unless($archive->open($path, ZipArchive::RDONLY) === true, 422, '请选择有效的 ZIP 或 APK 文件');
        try {
            abort_if($archive->numFiles === 0, 422, '压缩包为空');
            abort_if($extension === 'apk' && $archive->locateName('AndroidManifest.xml') === false, 422, '请选择有效的 APK 安装包');
        } finally {
            $archive->close();
        }
    }

    private function root(): string
    {
        return config('filesystems.client_packages');
    }
}
