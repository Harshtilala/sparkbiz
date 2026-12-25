<?php

namespace Database\Seeders;

use App\Models\Email;
use App\Models\User;
use Illuminate\Database\Seeder;

class DemoEmailSeeder extends Seeder
{
    /**
     * Optional sample emails for previewing the inbox UI without Google OAuth.
     * Run manually with: php artisan db:seed --class=DemoEmailSeeder
     */
    public function run(): void
    {
        /** @var array<int, string> $adminEmails */
        $adminEmails = config('mailmind.admin_emails', []);
        $targetEmail = $adminEmails[0] ?? 'sparkbiz@gmail.com';
        $user = User::query()->where('email', $targetEmail)->first();

        if (! $user) {
            $this->command?->warn("User {$targetEmail} not found. Run php artisan db:seed first.");

            return;
        }

        $samples = [
            [
                'gmail_message_id' => 'demo_001',
                'sender_name' => 'Accounts Team',
                'sender_email' => 'accounts@acmeclient.com',
                'subject' => 'Invoice #INV-2041 due on Friday',
                'ai_summary' => 'Acme Client attached Invoice #INV-2041 for December services and requested payment confirmation before Friday.',
                'ai_score' => 92,
                'category' => 'primary',
                'is_replied' => false,
                'body_text' => "Hi Team,\n\nPlease find Invoice #INV-2041 for December consulting services. Payment is due this Friday.\n\nBest regards,\nAccounts Team",
                'body_html' => '<p>Hi Team,</p><p>Please find <strong>Invoice #INV-2041</strong> for December consulting services. Payment is due this Friday.</p><p>Best regards,<br>Accounts Team</p>',
                'hours_ago' => 2,
            ],
            [
                'gmail_message_id' => 'demo_002',
                'sender_name' => 'Rahul Patel',
                'sender_email' => 'rahul@sparkbiz.example',
                'subject' => 'Client demo schedule moved to 3:00 PM',
                'ai_summary' => 'Rahul confirmed the MailMind client walkthrough is rescheduled to 3:00 PM today and asked to share staging notes beforehand.',
                'ai_score' => 84,
                'category' => 'primary',
                'is_replied' => true,
                'body_text' => "Hi,\n\nThe client demo has been moved to 3:00 PM today. Please share the staging URL 15 minutes before the call.\n\nThanks,\nRahul",
                'body_html' => '<p>Hi,</p><p>The client demo has been moved to <strong>3:00 PM today</strong>. Please share the staging URL 15 minutes before the call.</p><p>Thanks,<br>Rahul</p>',
                'hours_ago' => 5,
            ],
            [
                'gmail_message_id' => 'demo_003',
                'sender_name' => 'GitHub',
                'sender_email' => 'noreply@github.com',
                'subject' => 'Security alert: dependency update available',
                'ai_summary' => 'Automated notice highlighting a minor patch update available for a Composer dependency in your repository.',
                'ai_score' => 61,
                'category' => 'updates',
                'is_replied' => false,
                'body_text' => 'A patch update is available for one of your project dependencies. Review the advisory in your repository settings.',
                'body_html' => '<p>A patch update is available for one of your project dependencies. Review the advisory in your repository settings.</p>',
                'hours_ago' => 11,
            ],
            [
                'gmail_message_id' => 'demo_004',
                'sender_name' => 'Cloud Hosting Billing',
                'sender_email' => 'billing@cloudhost.example',
                'subject' => 'Monthly usage receipt for November',
                'ai_summary' => 'Your monthly cloud hosting receipt is ready; no further action is needed since auto-pay succeeded.',
                'ai_score' => 45,
                'category' => 'updates',
                'is_replied' => false,
                'body_text' => 'Thank you for your payment. Your November hosting receipt is now available in the billing portal.',
                'body_html' => '<p>Thank you for your payment. Your November hosting receipt is now available in the billing portal.</p>',
                'hours_ago' => 26,
            ],
            [
                'gmail_message_id' => 'demo_005',
                'sender_name' => 'Design Weekly',
                'sender_email' => 'newsletter@designweekly.example',
                'subject' => 'Clean UI patterns for internal business tools',
                'ai_summary' => 'Weekly newsletter covering practical layout patterns, typography hierarchy, and readable data tables.',
                'ai_score' => 28,
                'category' => 'promotions',
                'is_replied' => false,
                'body_text' => 'This week: why plain tables and clear spacing outperform cluttered dashboards in daily work tools.',
                'body_html' => '<p>This week: why plain tables and clear spacing outperform cluttered dashboards in daily work tools.</p><p><a href="https://example.com">Read issue</a></p>',
                'hours_ago' => 40,
            ],
            [
                'gmail_message_id' => 'demo_006',
                'sender_name' => 'LinkedIn',
                'sender_email' => 'messages@linkedin.example',
                'subject' => 'You appeared in 12 searches this week',
                'ai_summary' => 'Weekly LinkedIn activity summary showing profile search impressions and two new connection requests.',
                'ai_score' => 22,
                'category' => 'social',
                'is_replied' => false,
                'body_text' => 'You appeared in 12 searches this week and have 2 pending connection requests.',
                'body_html' => '<p>You appeared in <strong>12 searches</strong> this week and have 2 pending connection requests.</p>',
                'hours_ago' => 52,
            ],
            [
                'gmail_message_id' => 'demo_007',
                'sender_name' => 'Laravel India Forum',
                'sender_email' => 'digest@laravelforum.example',
                'subject' => 'Digest: Best practices for Gmail API rate limits',
                'ai_summary' => 'Forum thread discussing batch sizes, retry strategies, and avoiding duplicate records during email sync.',
                'ai_score' => 54,
                'category' => 'forums',
                'is_replied' => false,
                'body_text' => 'Popular discussion: capping syncs to 200 messages per run and using unique database constraints.',
                'body_html' => '<p>Popular discussion: capping syncs to 200 messages per run and using unique database constraints.</p>',
                'hours_ago' => 70,
            ],
            [
                'gmail_message_id' => 'demo_008',
                'sender_name' => 'Prize Desk',
                'sender_email' => 'winner@unknown-promo.example',
                'subject' => 'Claim your free gift voucher immediately',
                'ai_summary' => 'Suspicious promotional message urging you to click an external link to claim an unsolicited gift voucher.',
                'ai_score' => 8,
                'category' => 'spam',
                'is_replied' => false,
                'body_text' => 'Congratulations! Click here immediately to claim your voucher.',
                'body_html' => '<p>Congratulations! <script>alert("xss")</script><a href="javascript:alert(1)" onclick="alert(2)">Click here</a> immediately to claim your voucher.</p>',
                'hours_ago' => 96,
            ],
        ];

        foreach ($samples as $sample) {
            Email::query()->updateOrCreate(
                [
                    'user_id' => $user->id,
                    'gmail_message_id' => $sample['gmail_message_id'],
                ],
                [
                    'gmail_thread_id' => 'thr_'.$sample['gmail_message_id'],
                    'sender_name' => $sample['sender_name'],
                    'sender_email' => $sample['sender_email'],
                    'sender_raw' => "{$sample['sender_name']} <{$sample['sender_email']}>",
                    'subject' => $sample['subject'],
                    'snippet' => $sample['ai_summary'],
                    'body_text' => $sample['body_text'],
                    'body_html' => $sample['body_html'],
                    'category' => $sample['category'],
                    'label_ids' => [strtoupper($sample['category'])],
                    'is_replied' => $sample['is_replied'],
                    'received_at' => now()->subHours($sample['hours_ago']),
                    'ai_summary' => $sample['ai_summary'],
                    'ai_score' => $sample['ai_score'],
                    'priority' => Email::priorityFromScore($sample['ai_score']),
                    'ai_status' => 'done',
                ]
            );
        }
    }
}
