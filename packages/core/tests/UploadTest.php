<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Vanda\Attachments\Attachment;
use Vanda\Tests\Fixtures\UploadScreen;
use Vanda\Tests\Fixtures\User;
use Vanda\Panel;

beforeEach(function () {
    Storage::fake('public');
    $this->user = User::query()->create(['name' => 'Ivan', 'email' => 'ivan@example.com']);
    $this->actingAs($this->user);
});

function upload(string $field, ?UploadedFile $file): Illuminate\Testing\TestResponse
{
    $page = test()->getJson('/admin/upload', ['X-Vanda' => 'true'])->json();

    return test()->post('/admin/upload', array_filter(['type' => 'upload', 'field' => $field, 'snapshot' => $page['snapshot'], 'file' => $file]), ['X-Vanda' => 'true', 'Accept' => 'application/json']);
}

it('stores an uploaded file as an attachment', function () {
    $response = upload('files', UploadedFile::fake()->create('price list.pdf', 120, 'application/pdf'))->assertOk();
    $attachment = Attachment::query()->findOrFail($response->json('id'));

    expect($response->json())->toMatchArray(['name' => 'price list.pdf', 'extension' => 'pdf', 'mime' => 'application/pdf'])
        ->and($attachment->group)->toBe('docs')
        ->and($attachment->user_id)->toBe($this->user->id);
    Storage::disk('public')->assertExists($attachment->relativePath());
});

it('checks size and type against the field', function () {
    upload('cover', UploadedFile::fake()->image('big.jpg')->size(2048))->assertStatus(422)->assertJsonStructure(['errors' => ['cover']]);
    upload('cover', UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'))->assertStatus(422);
    upload('cover', UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'))->assertStatus(422);
    upload('files', UploadedFile::fake()->createWithContent('shell.php', '<?php echo 1;'))->assertStatus(422);
    upload('cover', UploadedFile::fake()->image('ok.jpg'))->assertOk();

    expect(Attachment::query()->count())->toBe(1);
});

it('never stores a file a browser would open as a page on the panel\'s domain', function () {
    $script = '<script>alert(document.cookie)</script>';
    $gif = "GIF89a\x01\x00\x01\x00\x00\xff\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x00;".$script;

    // A field that takes any file still refuses pages, scripts and names a server would run.
    foreach (['page.html', 'page.HTM', 'page.xhtml', 'page.shtml', 'icon.svg', 'feed.xml', 'app.js', 'shell.pHp ', 'shell.php.', 'shell.php7', 'shell.phtm'] as $name) {
        expect([$name, upload('any', UploadedFile::fake()->createWithContent($name, $script))->status()])->toBe([$name, 422]);
    }

    // An image field checks the content and the name: GIF bytes do not make page.html an image,
    // and a PNG is not stored as .txt.
    upload('cover', UploadedFile::fake()->createWithContent('page.html', $gif))->assertStatus(422);
    upload('cover', UploadedFile::fake()->image('picture.txt'))->assertStatus(422);
    upload('body', UploadedFile::fake()->createWithContent('page.html', $gif))->assertStatus(422);
    expect(Attachment::query()->count())->toBe(0);

    $notes = upload('any', UploadedFile::fake()->createWithContent('notes.txt', '<html>not a page here</html>'))->assertOk();
    $picture = upload('cover', UploadedFile::fake()->image('Photo.JPG'))->assertOk();
    expect($notes->json('extension'))->toBe('txt')
        ->and($picture->json('extension'))->toBe('jpg');

    // Named by the field, an SVG is accepted (serve such a disk from another domain).
    upload('logo', UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'))->assertOk();
    upload('logo', UploadedFile::fake()->createWithContent('logo.html', '<svg xmlns="http://www.w3.org/2000/svg"/>'))->assertStatus(422);
});

it('refuses uploads to fields that are not Upload fields of the screen', function () {
    upload('missing', UploadedFile::fake()->image('a.jpg'))->assertNotFound();
});

it('keeps only files that were already there or that this user uploaded', function () {
    $mine = upload('files', UploadedFile::fake()->create('a.txt', 1, 'text/plain'))->json('id');
    $foreign = Attachment::query()->create(['name' => 'x', 'original_name' => 'x.pdf', 'mime' => 'application/pdf', 'path' => '2026/', 'user_id' => 999])->id;

    Panel::test(UploadScreen::class)
        ->set('files', [$foreign, $mine, 'junk'])->assertSet('files', [$mine])
        ->set('cover', $foreign)->assertSet('cover', null);
});

it('describes the files already in the field', function () {
    $id = upload('files', UploadedFile::fake()->create('a.txt', 1, 'text/plain'))->json('id');

    $field = Panel::test(UploadScreen::class)->set('files', [$id])->call('save')->node('files');

    expect($field)->toMatchArray(['type' => 'upload', 'multiple' => true, 'accept' => '.pdf,.txt', 'maxFiles' => 2, 'maxSize' => 10485760])
        ->and($field['files'][0])->toMatchArray(['id' => $id, 'name' => 'a.txt', 'size' => 1024]);
});

it('keeps the URL of the file when the field targets URLs', function () {
    $response = upload('photo', UploadedFile::fake()->image('cover.jpg', 556, 322))->assertOk();
    $url = $response->json('value');
    $foreign = Attachment::query()->create(['name' => 'theirs', 'original_name' => 'x.jpg', 'mime' => 'image/jpeg', 'extension' => 'jpg', 'path' => 'photos/', 'disk' => 'public', 'user_id' => 999]);

    expect($url)->toStartWith('/storage/photos/')->toEndWith('.jpg')
        ->and(Attachment::query()->findOrFail($response->json('id'))->path)->toBe('photos/');

    Panel::test(UploadScreen::class)
        ->set('photo', '/storage/legacy/old-photo.jpg')->assertSet('photo', '/storage/legacy/old-photo.jpg')
        ->set('photo', $url)->assertSet('photo', $url)
        ->set('photo', '/storage/photos/theirs.jpg')->assertSet('photo', null)
        ->set('photo', '/etc/passwd')->assertSet('photo', null);

    expect($foreign->exists)->toBeTrue();
});

it('describes a stored URL even without an attachment behind it', function () {
    expect(Panel::test(UploadScreen::class)->node('photo')['files'])->toBe([[
        'name' => 'old-photo.jpg', 'mime' => 'image/jpeg', 'extension' => 'jpg', 'url' => '/storage/legacy/old-photo.jpg', 'value' => '/storage/legacy/old-photo.jpg',
    ]]);
});

it('sends the crops from the code to the browser', function () {
    expect(Panel::test(UploadScreen::class)->node('photo'))->toMatchArray([
        'crop' => [
            ['mode' => 'size', 'width' => 556, 'height' => 322, 'label' => 'Preview'],
            ['mode' => 'ratio', 'width' => 1, 'height' => 1, 'label' => 'Square', 'maxWidth' => 1200, 'minWidth' => 300, 'minHeight' => 300],
        ],
        'customCrop' => true,
    ])->and(Panel::test(UploadScreen::class)->node('cover'))->not->toHaveKey('crop');
});

it('uploads into a repeater row and keeps only own files there', function () {
    $mine = upload('slides.0.image', UploadedFile::fake()->image('slide.jpg'))->assertOk()->json('value');
    $foreign = Attachment::query()->create(['name' => 'x', 'original_name' => 'x.jpg', 'mime' => 'image/jpeg', 'path' => '2026/', 'user_id' => 999])->id;

    upload('slides.x.image', UploadedFile::fake()->image('slide.jpg'))->assertNotFound();
    upload('slides.0.title', UploadedFile::fake()->image('slide.jpg'))->assertNotFound();

    $screen = Panel::test(UploadScreen::class)
        ->set('slides', [['title' => 'One', 'image' => $mine], ['title' => 'Two', 'image' => $foreign]])
        ->assertSet('slides', [['title' => 'One', 'image' => $mine], ['title' => 'Two', 'image' => null]])
        // Rows swapped: the file moves with its row.
        ->set('slides', [['title' => 'Two'], ['title' => 'One', 'image' => $mine]])
        ->assertSet('slides', [['title' => 'Two'], ['title' => 'One', 'image' => $mine]])
        ->call('save');

    expect($screen->node('slides')['fields'][1]['files'][0])->toMatchArray(['id' => $mine, 'name' => 'slide.jpg', 'value' => $mine]);
});

it('uploads images into a rich text that allows it, and only images', function () {
    $response = upload('body', UploadedFile::fake()->image('chart.png', 800, 600))->assertOk();

    expect($response->json('value'))->toStartWith('/storage/')->toEndWith('.png')
        ->and(Attachment::query()->findOrFail($response->json('id'))->group)->toBe('richtext');

    upload('body', UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'))->assertStatus(422);
    upload('body', UploadedFile::fake()->image('huge.jpg')->size(2048))->assertStatus(422);
    upload('note', UploadedFile::fake()->image('chart.png'))->assertNotFound();

    expect(Panel::test(UploadScreen::class)->node('body'))->toMatchArray(['type' => 'richtext', 'uploads' => 1048576]);
});

it('asks the browser for WebP pictures in picture fields only', function () {
    $screen = Panel::test(UploadScreen::class);

    expect($screen->node('photo')['webp'])->toBe(Vanda\Fields\Upload::WEBP_QUALITY)
        ->and(Vanda\Fields\Upload::make('a')->image()->webpQuality())->toBe(85)
        ->and(Vanda\Fields\Upload::make('a')->avatar('Ivan')->webpQuality())->toBe(85)
        ->and(Vanda\Fields\Upload::make('a')->accept('image/jpeg,image/png,image/webp')->webpQuality())->toBe(85)
        ->and(Vanda\Fields\Upload::make('a')->image()->webp(92)->webpQuality())->toBe(92)
        ->and(Vanda\Fields\Upload::make('a')->image()->keepFormat()->webpQuality())->toBeNull()
        // Documents keep their files; a field without accept() converts only when asked.
        ->and(Vanda\Fields\Upload::make('a')->accept('image/*,.pdf')->webpQuality())->toBeNull()
        ->and(Vanda\Fields\Upload::make('a')->webpQuality())->toBeNull()
        ->and(Vanda\Fields\Upload::make('a')->webp()->webpQuality())->toBe(85)
        // A field that refuses WebP never gets it.
        ->and(Vanda\Fields\Upload::make('a')->accept('image/jpeg,image/png')->webpQuality())->toBeNull()
        ->and(fn () => Vanda\Fields\Upload::make('a')->accept('image/png')->webp()->webpQuality())->toThrow(Vanda\VandaException::class, 'Add "image/webp" to accept()')
        ->and(fn () => Vanda\Fields\Upload::make('a')->webp(0))->toThrow(Vanda\VandaException::class, 'from 1 to 100')
        ->and(Vanda\Fields\RichText::make('a')->uploads()->toSchema(new Vanda\Schema\SchemaContext(new Vanda\Tests\Fixtures\UploadScreen, []))['webp'])->toBe(85)
        ->and(Vanda\Fields\TinyMce::make('a')->uploads(5, webp: null)->toSchema(new Vanda\Schema\SchemaContext(new Vanda\Tests\Fixtures\UploadScreen, [])))->not->toHaveKey('webp');
});

it('stores a WebP picture the browser made under its own extension', function () {
    $value = upload('photo', UploadedFile::fake()->createWithContent('photo.webp', base64_decode('UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEADsD+JaQAA3AAAAAA')))->assertOk()->json('value');

    expect($value)->toEndWith('.webp');
});

/** What the "File details" window sends: the page's own state and snapshot with the changes of the test. */
function saveFile(string $field, mixed $file, array $details, array $state = []): Illuminate\Testing\TestResponse
{
    $page = test()->getJson('/admin/upload', ['X-Vanda' => 'true'])->json();

    return test()->postJson('/admin/upload', [
        'type' => 'file', 'field' => $field, 'file' => $file, 'details' => $details,
        'snapshot' => $page['snapshot'], 'state' => [...$page['state'], ...$state],
    ], ['X-Vanda' => 'true']);
}

it('saves the name and description of a file and leaves the file where it is', function () {
    $uploaded = upload('files', UploadedFile::fake()->create('example.pdf', 1, 'application/pdf'))->assertOk();
    $id = $uploaded->json('id');

    expect($uploaded->json())->toHaveKeys(['alt', 'description']);

    saveFile('files', $id, ['name' => ' Инструкция OptiBond ', 'alt' => 'not a picture', 'description' => '  '], ['files' => [$id]])
        ->assertOk()
        ->assertJson(['id' => $id, 'name' => 'Инструкция OptiBond', 'description' => null, 'extension' => 'pdf', 'url' => $uploaded->json('url'), 'value' => $id]);

    $attachment = Attachment::query()->findOrFail($id);
    expect($attachment->original_name)->toBe('Инструкция OptiBond')
        ->and($attachment->alt)->toBeNull()
        ->and($attachment->url())->toBe($uploaded->json('url'));
    Storage::disk('public')->assertExists($attachment->relativePath());
});

it('saves the alternative text of a picture in a repeater row', function () {
    $id = upload('slides.0.image', UploadedFile::fake()->image('slide.jpg'))->json('id');

    saveFile('slides.1.image', $id, ['name' => 'slide.jpg', 'alt' => 'Врач у кресла', 'description' => 'Для главной'], ['slides' => [['title' => 'One'], ['title' => 'Two', 'image' => $id]]])
        ->assertOk()->assertJson(['alt' => 'Врач у кресла', 'description' => 'Для главной']);

    expect(Attachment::query()->findOrFail($id)->only('alt', 'description'))->toBe(['alt' => 'Врач у кресла', 'description' => 'Для главной']);
});

it('checks the details of a file', function () {
    $id = upload('files', UploadedFile::fake()->create('a.txt', 1, 'text/plain'))->json('id');

    saveFile('files', $id, ['name' => '   '], ['files' => [$id]])->assertStatus(422)->assertJsonStructure(['errors' => ['name']]);
    saveFile('files', $id, ['name' => str_repeat('a', 256), 'description' => str_repeat('b', 2001)], ['files' => [$id]])
        ->assertStatus(422)->assertJsonStructure(['errors' => ['name', 'description']]);
    saveFile('files', $id, ['name' => ['x']], ['files' => [$id]])->assertStatus(422);

    expect(Attachment::query()->findOrFail($id)->original_name)->toBe('a.txt');
});

it('saves the details only of files the field holds, in a field that has details', function () {
    $mine = upload('files', UploadedFile::fake()->create('a.txt', 1, 'text/plain'))->json('id');
    $foreign = Attachment::query()->create(['name' => 'x', 'original_name' => 'x.pdf', 'mime' => 'application/pdf', 'path' => '2026/', 'user_id' => 999])->id;
    $details = ['name' => 'Renamed'];

    // Another user's file, a file the field does not hold, no file at all.
    saveFile('files', $foreign, $details, ['files' => [$foreign]])->assertNotFound();
    saveFile('files', $mine, $details, ['files' => []])->assertNotFound();
    saveFile('files', null, $details, ['files' => [$mine]])->assertNotFound();
    // A field without ->details(), a read-only one, one that is not there.
    saveFile('any', $mine, $details, ['any' => $mine])->assertNotFound();
    saveFile('archive', $mine, $details, ['archive' => [$mine]])->assertNotFound();
    saveFile('missing', $mine, $details)->assertNotFound();

    expect(Attachment::query()->pluck('original_name')->all())->toBe(['a.txt', 'x.pdf']);
});

it('sends the details to the browser only when the field shows them', function () {
    $id = upload('files', UploadedFile::fake()->create('a.txt', 1, 'text/plain'))->json('id');
    $screen = Panel::test(UploadScreen::class)->set('files', [$id])->set('any', $id)->call('save');

    expect($screen->node('files'))->toHaveKey('details', true)
        ->and($screen->node('files')['files'][0])->toHaveKeys(['alt', 'description'])
        ->and($screen->node('any'))->not->toHaveKey('details')
        ->and($screen->node('any')['files'][0])->not->toHaveKey('description')
        ->and(fn () => Vanda\Fields\Upload::make('a')->avatar('Ivan')->details()->toSchema(new Vanda\Schema\SchemaContext(new UploadScreen, [])))
        ->toThrow(Vanda\VandaException::class, 'Remove ->details()');
});
