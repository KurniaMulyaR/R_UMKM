<?php

namespace Tests\Feature;

use App\Mail\CommunityNotificationMail;
use App\Support\Community;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CommunityReplyImageEmailTest extends TestCase
{
    use RefreshDatabase;

    private function prepare(): string
    {
        Storage::fake('local');
        Mail::fake();
        $this->post('/setup', [
            'owner_name' => 'Pemilik Uji', 'business_name' => 'Warung Uji', 'business_type' => 'grocery',
            'phone' => '081234567890', 'password' => 'rahasia123', 'password_confirmation' => 'rahasia123',
        ])->assertRedirect(route('dashboard'));
        foreach (['081234567892' => 'Kasir Satu', '081234567893' => 'Kasir Dua'] as $phone => $name) {
            $this->post(route('staff.store'), ['name' => $name, 'phone' => $phone, 'role' => 'cashier', 'password' => 'kasir12345', 'password_confirmation' => 'kasir12345'])->assertSessionHasNoErrors();
        }
        $this->one();
        $this->post(route('community.store'), ['category' => 'cara-pakai', 'kind' => 'question', 'title' => 'Bagaimana cara retur barang?', 'body' => 'Mohon petunjuk caranya ya.', 'adult' => 1])->assertSessionHasNoErrors();

        return (string) DB::table('community_posts')->value('id');
    }

    private function loginAs(string $identity, string $password): void
    {
        $this->post('/logout');
        $this->post('/login', ['identity' => $identity, 'password' => $password])->assertRedirect(route('dashboard'));
    }

    private function one(): void
    {
        $this->loginAs('081234567892', 'kasir12345');
    }

    private function two(): void
    {
        $this->loginAs('081234567893', 'kasir12345');
    }

    private function userId(string $phone): string
    {
        return (string) DB::table('users')->where('phone', $phone)->value('id');
    }

    public function test_reply_images_need_pledge_and_follow_reply_visibility(): void
    {
        $postId = $this->prepare();
        $this->two();
        $this->post(route('community.reply', $postId), ['body' => 'Ini langkahnya.', 'images' => [UploadedFile::fake()->image('a.png')]])->assertSessionHasErrors('redacted');
        $this->post(route('community.reply', $postId), ['body' => 'Ini langkahnya.', 'redacted' => 1, 'images' => [UploadedFile::fake()->image('a.png'), UploadedFile::fake()->image('b.png'), UploadedFile::fake()->image('c.png')]])->assertSessionHasErrors('images');
        $this->post(route('community.reply', $postId), ['body' => 'Ini langkahnya.', 'redacted' => 1, 'images' => [UploadedFile::fake()->create('x.pdf', 5, 'application/pdf')]])->assertSessionHasErrors('images.0');
        $this->assertSame(0, DB::table('community_replies')->count());

        $this->post(route('community.reply', $postId), ['body' => 'Ini langkahnya.', 'redacted' => 1, 'images' => [UploadedFile::fake()->image('a.png', 500, 300)]])->assertSessionHasNoErrors();
        $replyId = (string) DB::table('community_replies')->value('id');
        $imageId = (string) DB::table('community_images')->value('id');
        $this->assertSame($replyId, DB::table('community_images')->value('reply_id'));
        $this->get(route('community.show', $postId))->assertOk()->assertSee(route('community.image', $imageId), false);

        $this->one();
        $this->get(route('community.image', $imageId))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        DB::table('community_replies')->where('id', $replyId)->update(['status' => 'hidden']);
        $this->get(route('community.image', $imageId))->assertNotFound();
        DB::table('users')->where('phone', '081234567890')->update(['is_platform_admin' => true]);
        $this->loginAs('081234567890', 'rahasia123');
        $this->get(route('community.image', $imageId))->assertOk();
    }

    public function test_email_is_opt_in_and_requires_an_address(): void
    {
        $postId = $this->prepare();
        $this->post(route('community.notifications.email'), ['enabled' => 1])->assertSessionHasErrors('enabled');
        $this->assertFalse((bool) DB::table('users')->where('phone', '081234567892')->value('community_email_optin'));

        $this->two();
        $this->post(route('community.reply', $postId), ['body' => 'Balasan pertama untuk kamu.'])->assertSessionHasNoErrors();
        Mail::assertNothingSent();

        DB::table('users')->where('phone', '081234567892')->update(['email' => 'satu@example.com']);
        $this->one();
        $this->get(route('community.notifications'))->assertOk()->assertSee('Kirim juga ke email');
        $this->post(route('community.notifications.email'), ['enabled' => 1])->assertSessionHasNoErrors();
        $this->assertTrue((bool) DB::table('users')->where('phone', '081234567892')->value('community_email_optin'));

        $this->two();
        $this->post(route('community.reply', $postId), ['body' => 'Balasan kedua untuk kamu.'])->assertSessionHasNoErrors();
        Mail::assertSent(CommunityNotificationMail::class, fn ($mail) => $mail->hasTo('satu@example.com') && str_contains($mail->text, 'membalas tulisanmu') && str_contains($mail->url, $postId));
        Mail::assertSent(CommunityNotificationMail::class, 1);
        $this->assertNotNull(DB::table('community_notifications')->whereNotNull('emailed_at')->value('emailed_at'));

        $this->one();
        $this->post(route('community.notifications.email'), ['enabled' => 0])->assertSessionHasNoErrors();
        $this->two();
        $this->post(route('community.reply', $postId), ['body' => 'Balasan ketiga untuk kamu.'])->assertSessionHasNoErrors();
        Mail::assertSent(CommunityNotificationMail::class, 1);
    }

    public function test_email_is_capped_at_five_per_hour_and_failures_do_not_break_notifications(): void
    {
        $this->prepare();
        $userId = $this->userId('081234567892');
        DB::table('users')->where('id', $userId)->update(['email' => 'satu@example.com', 'community_email_optin' => true]);
        foreach (range(1, 7) as $n) {
            Community::notify($userId, 'reply', null, "Notifikasi nomor {$n}");
        }
        Mail::assertSent(CommunityNotificationMail::class, 5);
        $this->assertSame(7, DB::table('community_notifications')->where('user_id', $userId)->count());
        $this->travel(2)->hours();
        Community::notify($userId, 'reply', null, 'Notifikasi setelah jeda');
        Mail::assertSent(CommunityNotificationMail::class, 6);
    }
}
