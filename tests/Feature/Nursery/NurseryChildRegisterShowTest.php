<?php

declare(strict_types=1);

namespace Tests\Feature\Nursery;

use App\Models\Nursery\Child;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\NurseryTestCase;

final class NurseryChildRegisterShowTest extends NurseryTestCase
{
    #[Test]
    public function register_then_show_and_index_succeed(): void
    {
        $response = $this->post(route('nursery.children.store'), [
            'name' => 'حمد',
            'gender' => 'male',
            'date_of_birth' => '2022-01-25',
            'guardian_name' => 'ولي حمد',
            'guardian_phone' => '0501111222',
            'guardian_relationship' => 'father',
        ]);

        $response->assertRedirect();
        $child = Child::query()->where('user_id', $this->tenant->id)->where('name', 'حمد')->first();
        $this->assertNotNull($child);

        $this->get(route('nursery.children.show', $child))
            ->assertOk()
            ->assertSee('حمد')
            ->assertSee('واتساب ولي الأمر')
            ->assertSee('فتح واتساب');
        $this->get(route('nursery.children.index'))
            ->assertOk()
            ->assertSee('حمد')
            ->assertSee('واتساب ولي الأمر');

        $this->from(route('nursery.children.create'))
            ->post(route('nursery.children.store'), [
                'name' => 'حمد',
                'gender' => 'male',
                'date_of_birth' => '2022-01-25',
                'guardian_name' => 'ولي حمد',
                'guardian_phone' => '0501111222',
            ])
            ->assertRedirect(route('nursery.children.show', $child))
            ->assertSessionHas('success');
    }

    #[Test]
    public function register_stores_social_media_photo_consent(): void
    {
        $this->get(route('nursery.children.create'))
            ->assertOk()
            ->assertSee('الموافقة على تصوير الطفل في وسائل التواصل');

        $this->post(route('nursery.children.store'), [
            'name' => 'نورة',
            'gender' => 'female',
            'guardian_name' => 'ولي نورة',
            'guardian_phone' => '0507777888',
            'social_media_photo_consent' => '1',
        ])->assertRedirect();

        $child = Child::query()->where('name', 'نورة')->firstOrFail();
        $this->assertTrue($child->social_media_photo_consent);

        $this->get(route('nursery.children.show', $child))
            ->assertOk()
            ->assertSee('موافق');
    }

    #[Test]
    public function register_with_avatar_stores_attachment(): void
    {
        Storage::fake('public');
        $avatar = UploadedFile::fake()->image('hamoudi-avatar.png', 160, 160);

        $this->post(route('nursery.children.store'), [
            'name' => 'حمودي',
            'gender' => 'male',
            'date_of_birth' => '2022-05-25',
            'guardian_name' => 'ولي حمودي',
            'guardian_phone' => '0502222333',
            'avatar' => $avatar,
        ])
            ->assertRedirect()
            ->assertSessionMissing('warning')
            ->assertSessionMissing('error');

        $child = Child::query()
            ->where('user_id', $this->tenant->id)
            ->where('name', 'حمودي')
            ->first();
        $this->assertNotNull($child);

        $child->load('attachments');
        $this->assertNotNull($child->avatarAttachment());
        $this->assertNotNull($child->firstImageUrl());
        $this->assertTrue(Storage::disk('public')->exists((string) $child->avatarAttachment()->file_path));
    }

    #[Test]
    public function archive_and_restore_from_index_menu(): void
    {
        $this->post(route('nursery.children.store'), [
            'name' => 'راشد',
            'gender' => 'male',
            'date_of_birth' => '2021-09-10',
            'guardian_name' => 'ولي راشد',
            'guardian_phone' => '0503333444',
        ])->assertRedirect();

        $child = Child::query()
            ->where('user_id', $this->tenant->id)
            ->where('name', 'راشد')
            ->firstOrFail();

        $this->from(route('nursery.children.index'))
            ->patch(route('nursery.children.archive', $child))
            ->assertRedirect(route('nursery.children.index'))
            ->assertSessionHas('success');

        $this->assertSame(Child::STATUS_INACTIVE, $child->fresh()->status);

        $this->from(route('nursery.children.index'))
            ->patch(route('nursery.children.restore', $child))
            ->assertRedirect(route('nursery.children.index'))
            ->assertSessionHas('success');

        $this->assertSame(Child::STATUS_ACTIVE, $child->fresh()->status);
    }

    #[Test]
    public function permanent_delete_from_index_menu_removes_child(): void
    {
        $this->post(route('nursery.children.store'), [
            'name' => 'تميم',
            'gender' => 'male',
            'date_of_birth' => '2021-03-01',
            'guardian_name' => 'ولي تميم',
            'guardian_phone' => '0505555666',
        ])->assertRedirect();

        $child = Child::query()
            ->where('user_id', $this->tenant->id)
            ->where('name', 'تميم')
            ->firstOrFail();

        $this->from(route('nursery.children.index'))
            ->delete(route('nursery.children.destroy', $child))
            ->assertRedirect(route('nursery.children.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('nursery_children', ['id' => $child->id]);
    }
}
