<?php

namespace Tests\Feature;

use App\Mail\AccountPasswordLink;
use App\Mail\ContactAcknowledgement;
use App\Mail\LaunchAlert;
use App\Mail\MailTest;
use App\Mail\VerifyEmail;
use App\Mail\WinnerContactOverdue;
use App\Models\NewsletterSubscriber;
use App\Models\User;
use App\Services\CheckoutService;
use App\Services\LaunchAlerts;
use App\Services\Payments\PaymentResult;
use App\Support\PlainTextPart;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Sprouthub\Verity\Mail\PlainNotice;
use Symfony\Component\Mime\Email;
use Tests\Concerns\VerityFakes;
use Tests\TestCase;

/**
 * What spam filters look at, on the messages as they're actually sent: one sender, Reply-To the contact address,
 * a plain-text part, one-click unsubscribe on marketing email only, and calm subject lines.
 */
class EmailDeliverabilityTest extends TestCase
{
    use RefreshDatabase, VerityFakes;

    private const MARKETING = [LaunchAlert::class, \App\Mail\LaunchAlertConfirmation::class];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeVerity();
        // The real mailer (array transport), not fakeVerity's Mail::fake(): headers are only on the built message.
        Mail::swap(new \Illuminate\Mail\MailManager($this->app));
        // As on production with nothing in .env (a developer's own .env may differ). The defaults themselves:
        // test_the_sender_and_reply_to_are_configurable.
        config(['mail.from' => ['address' => 'hello@wdscompetitions.co.uk', 'name' => 'WDS Competitions'], 'mail.reply_to' => ['address' => 'sales@wdsoriginals.com', 'name' => 'WDS Competitions']]);
        config(['mail.default' => 'array', 'app.url' => 'https://api.wdscompetitions.co.uk', 'raffle.frontend_url' => 'https://wdscompetitions.co.uk']);
    }

    /** @return array<int, Email> everything sent through the array mailer so far */
    private function sent(): array
    {
        return array_map(fn ($m) => $m->getOriginalMessage(), iterator_to_array(Mail::mailer('array')->getSymfonyTransport()->messages()));
    }

    /** One of each kind, through the real flows where there is one. */
    private function sendEverything(): array
    {
        $c = $this->publishedCompetition(['title' => 'Test car', 'total_tickets' => 100]);
        $ref = $this->postJson('/api/checkout', [
            'customer' => ['email' => 'alex@example.com', 'name' => 'Alex Smith', 'phone' => '0', 'dateOfBirth' => '1990-05-05'],
            'items' => [['competitionId' => $c->id, 'qty' => 1]], 'ageConfirmed' => true, 'termsAccepted' => true,
        ])->assertOk()->json('reference');
        app(CheckoutService::class)->handlePaymentResult(new PaymentResult($ref, 'paid'));          // order confirmation
        $this->postJson('/api/contact', ['name' => 'Jo Bloggs', 'email' => 'jo@example.com', 'message' => 'Hello'])->assertOk(); // enquiry + acknowledgement
        $sub = app(LaunchAlerts::class)->subscribe('fan@example.com', null, 'home')['subscriber'];   // launch alert confirmation

        $user = User::factory()->create(['email' => 'sam@example.com']);
        Mail::to('sam@example.com')->send(new VerifyEmail($user));
        Mail::to('sam@example.com')->send(new AccountPasswordLink($user, 'https://wdscompetitions.co.uk/reset-password?token=x', false));
        Mail::to('sam@example.com')->send(new LaunchAlert($c, $sub->unsubscribe_token));
        Mail::to('ops@example.com')->send(new MailTest('array'));
        Mail::to('ops@example.com')->send(new WinnerContactOverdue("Two winners\nhaven't been contacted", 2));
        Mail::to('ops@example.com')->send(new PlainNotice('Verity: test', "Line one\nLine <two> & three"));

        return [$sub, $ref];
    }

    public function test_every_email_has_one_sender_reply_to_and_a_plain_text_part(): void
    {
        $this->sendEverything();
        $messages = $this->sent();
        $this->assertGreaterThanOrEqual(10, count($messages));
        foreach ($messages as $m) {
            $subject = $m->getSubject();
            $enquiry = str_starts_with($subject, 'Website enquiry');
            $from = $m->getFrom()[0];
            // An enquiry goes to staff from the no-reply address, Reply-To the customer, so they can answer it.
            $this->assertSame($enquiry ? 'noreply@wdscompetitions.co.uk' : 'hello@wdscompetitions.co.uk', $from->getAddress(), $subject);
            $this->assertSame('WDS Competitions', $from->getName(), $subject);
            $this->assertSame([$enquiry ? 'jo@example.com' : 'sales@wdsoriginals.com'], array_map(fn ($a) => $a->getAddress(), $m->getReplyTo()), $subject);
            $this->assertNotEmpty($m->getHtmlBody(), $subject);
            $this->assertIsString($m->getTextBody(), "{$subject}: no plain-text part");
        }
    }

    public function test_a_plain_text_part_is_made_for_html_only_email(): void
    {
        $this->sendEverything();
        $notice = collect($this->sent())->first(fn (Email $m) => $m->getSubject() === 'Verity: test');
        $this->assertSame("Line one\nLine <two> & three\n", $notice->getTextBody());
        $overdue = collect($this->sent())->first(fn (Email $m) => str_starts_with($m->getSubject(), 'Winner contact overdue'));
        $this->assertSame("Two winners\nhaven't been contacted\n", $overdue->getTextBody());
        $this->assertSame("Hi\n\nSee it (https://x.test/a) now.\n", PlainTextPart::fromHtml('<style>p{}</style><p>Hi</p><p>See <a href="https://x.test/a">it</a>&nbsp;now.</p>'));
    }

    public function test_marketing_has_one_click_unsubscribe_and_transactional_email_has_no_marketing(): void
    {
        [$sub] = $this->sendEverything();
        $oneClick = "<https://api.wdscompetitions.co.uk/api/launch-alerts/unsubscribe/{$sub->unsubscribe_token}>";
        $marketing = 0;
        foreach ($this->sent() as $m) {
            $h = $m->getHeaders();
            $subject = $m->getSubject();
            if (str_starts_with($subject, "It's live") || $subject === "You're on the list") {
                $marketing++;
                $this->assertSame($oneClick, $h->get('List-Unsubscribe')?->getBodyAsString(), $subject);
                $this->assertSame('List-Unsubscribe=One-Click', $h->get('List-Unsubscribe-Post')?->getBodyAsString(), $subject);
                $this->assertStringContainsString("https://wdscompetitions.co.uk/unsubscribe/{$sub->unsubscribe_token}", (string) $m->getTextBody());
                continue;
            }
            $this->assertFalse($h->has('List-Unsubscribe'), $subject);
            $body = $m->getHtmlBody().$m->getTextBody();
            foreach (['unsubscribe', 'See the competitions', 'Enter now', 'Enter another', 'is open for entries'] as $promo) {
                $this->assertStringNotContainsStringIgnoringCase($promo, $body, "{$subject}: {$promo}");
            }
        }
        $this->assertSame(2, $marketing);

        // The one-click POST (RFC 8058) from a mail provider's server, many people behind one IP: never rate limited.
        $tokens = collect(range(1, 30))->map(fn ($i) => app(LaunchAlerts::class)->subscribe("fan{$i}@example.com", null, 'home')['subscriber']->unsubscribe_token);
        foreach ($tokens as $token) {
            $this->withServerVariables(['REMOTE_ADDR' => '209.85.220.41'])
                ->call('POST', "/api/launch-alerts/unsubscribe/{$token}", ['List-Unsubscribe' => 'One-Click'])->assertOk();
        }
        $this->assertSame(1, NewsletterSubscriber::subscribed()->count()); // fan@example.com, above
    }

    public function test_only_the_launch_emails_are_marketing_and_only_the_enquiry_sets_its_own_sender(): void
    {
        foreach (glob(app_path('Mail/*.php')) as $file) {
            $class = 'App\\Mail\\'.basename($file, '.php');
            $src = file_get_contents($file);
            $this->assertSame(in_array($class, self::MARKETING, true), str_contains($src, 'List-Unsubscribe'), $class);
            $this->assertSame($class === \App\Mail\ContactEnquiry::class, str_contains($src, 'from:') || str_contains($src, 'replyTo'), $class);
        }
    }

    public function test_the_sender_and_reply_to_are_configurable(): void
    {
        config(['mail.from.address' => 'news@wdscompetitions.co.uk', 'mail.reply_to.address' => 'help@example.com']);
        app('mail.manager')->forgetMailers();
        Mail::to('sam@example.com')->send(new ContactAcknowledgement);
        $m = $this->sent()[0];
        $this->assertSame('news@wdscompetitions.co.uk', $m->getFrom()[0]->getAddress());
        $this->assertSame('help@example.com', $m->getReplyTo()[0]->getAddress());

        $config = file_get_contents(config_path('mail.php'));
        $this->assertStringContainsString("env('MAIL_FROM_ADDRESS', 'hello@wdscompetitions.co.uk')", $config);
        $this->assertStringContainsString("env('MAIL_REPLY_TO_ADDRESS', env('CONTACT_EMAIL', 'sales@wdsoriginals.com'))", $config);
    }

    public function test_subject_lines_are_calm(): void
    {
        $this->sendEverything();
        foreach ($this->sent() as $m) {
            $subject = $m->getSubject();
            $this->assertStringNotContainsString('!', $subject);
            $this->assertDoesNotMatchRegularExpression('/\b(win|won|winner|winning)\b/i', preg_replace('/^(Website enquiry|Winner contact overdue).*/', '', str_replace('Test car', '', $subject)), $subject);
            // Order references (WDS-THNQEK) are capitals by design.
            $this->assertDoesNotMatchRegularExpression('/\b[A-Z]{5,}\b/', preg_replace('/\bWDS-[A-Z0-9]+/', '', $subject), $subject);
        }
    }
}
