<?php

namespace KimaiPlugin\WeeklyTargetsBundle\Command;

use App\Repository\UserRepository;
use App\Timesheet\DateTimeFactory;
use KimaiPlugin\WeeklyTargetsBundle\Reporting\DateTimeFormat;
use KimaiPlugin\WeeklyTargetsBundle\Reporting\WeeklyTargetsCalculator;
use KimaiPlugin\WeeklyTargetsBundle\WeeklyTargetsBundle;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Pushes the weekly summary of one user and one week (by default the previous one) to ntfy: title "Kimai: week N, M of
 * K targets met" with one status tag; then the targets with the planned ("at least") total and the time without a
 * target, all the time tracked by customer with the week's total, and the week's dates. Durations rounded to the
 * minute ("2 h 40 min"); dates and times in the plugin's format (Settings → Weekly targets). Weeks without targets still
 * get the time by customer. Meant to run once a week from cron.
 *
 * Settings come from the environment: WEEKLY_TARGETS_NTFY_URL (e.g. https://ntfy.example.com, required),
 * WEEKLY_TARGETS_NTFY_TOPIC (default "kimai-weekly-targets"), WEEKLY_TARGETS_NTFY_TOKEN (access token, optional),
 * WEEKLY_TARGETS_NTFY_ICON (URL of a JPEG or PNG shown as the notification's icon, optional) and
 * WEEKLY_TARGETS_KIMAI_URL (Kimai's public address, optional: tapping the notification opens the week's report).
 */
#[AsCommand(name: 'weekly-targets:notify', description: 'Push the weekly targets of a week (default: the previous one) to ntfy')]
final class NotifyCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly WeeklyTargetsCalculator $calculator,
        private readonly HttpClientInterface $client,
        private readonly TranslatorInterface $translator,
        private readonly DateTimeFormat $format,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'Username whose tracked time is compared with the targets')
            ->addOption('week', null, InputOption::VALUE_REQUIRED, 'Any day of the week to report, YYYY-MM-DD (default: the previous week)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print the notification instead of sending it');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $username = (string) $input->getOption('user');
        $user = $username === '' ? null : $this->users->findByUsername($username);
        if ($user === null) {
            $output->writeln('<error>Unknown or missing --user</error>');

            return Command::INVALID;
        }

        $dateTimeFactory = DateTimeFactory::createByUser($user);
        if (null !== ($week = $input->getOption('week'))) {
            $date = \DateTime::createFromFormat('!Y-m-d', (string) $week, $dateTimeFactory->getTimezone());
            if ($date === false) {
                $output->writeln('<error>--week must be a date as YYYY-MM-DD</error>');

                return Command::INVALID;
            }
        } else {
            $date = $dateTimeFactory->getStartOfWeek()->modify('-1 week');
        }
        $begin = $dateTimeFactory->getStartOfWeek($date);
        $end = $dateTimeFactory->getEndOfWeek($date);
        $report = $this->calculator->calculate($user, $begin, $end);

        $locale = $user->getLanguage();
        $t = fn (string $id, array $parameters = []): string => $this->translator->trans($id, $parameters, 'messages', $locale);

        $lines = [];
        $count = 0;
        $met = 0;
        foreach ($report['groups'] as $group) {
            $targets = [];
            if ($group['own_target']) {
                $targets[] = [$group['customer']?->getName() ?? '', $group['line']];
            }
            foreach ($group['rows'] as $row) {
                if ($row['line']['target'] !== null) {
                    $targets[] = [$row['project']->getName(), $row['line']];
                }
            }
            foreach ($targets as [$name, $line]) {
                $count++;
                $met += $line['ok'] ? 1 : 0;
                $lines[] = '- ' . ($line['ok'] ? '✅' : '❌') . ' ' . $this->md($name) . ': ' . $t('weekly_targets.notify_line', [
                    '%tracked%' => $this->duration($line['actual']),
                    '%target%' => ($line['type'] === WeeklyTargetsBundle::TYPE_AT_MOST ? '≤ ' : '≥ ') . $this->duration($line['target']),
                    '%diff%' => $this->duration($line['diff'], true),
                ]);
            }
        }
        if ($count === 0 && $report['tracked_total'] <= 0) {
            $output->writeln('No weekly targets and no time tracked: nothing to send.');

            return Command::SUCCESS;
        }

        // Markdown (ntfy renders it in its apps, in the notification too), in the style of the server's other
        // notifications: blocks apart by a blank line (else a line after a list joins its last item), each a bold
        // heading and a list. No tables: the notification shade does not draw them. The targets first, since a
        // collapsed notification shows only the title and the first lines; the count of targets met is in the title only
        $tracked = $report['tracked_total'];
        $number = (string) (int) $begin->format('W');
        $title = $count > 0
            ? $t('weekly_targets.notify_title', ['%number%' => $number, '%met%' => (string) $met, '%targets%' => (string) $count])
            : $t('weekly_targets.notify_title_no_targets', ['%number%' => $number, '%tracked%' => $this->duration($tracked)]);
        $message = [];
        if ($count > 0) {
            $heading = '**' . $t('weekly_targets.notify_targets') . '**';
            if ($report['total'] !== null) {
                $heading .= ': ' . $this->md($t('weekly_targets.notify_planned', [
                    '%tracked%' => $this->duration($report['total']['actual']),
                    '%target%' => $this->duration($report['total']['target']),
                    '%percent%' => (string) round($report['total']['percent']),
                ]));
            }
            array_push($message, $heading, ...$lines);
            if ($report['untargeted_actual'] > 0) {
                $message[] = '- ' . $this->md($t('weekly_targets.notify_untargeted', ['%tracked%' => $this->duration($report['untargeted_actual'])]));
            }
            $message[] = '';
        }
        // what the week went into: every customer worked on, longest first, with its share; their sum in the heading
        $message[] = '**' . $t('weekly_targets.notify_customers') . '**: ' . $this->duration($tracked);
        foreach ($report['by_customer'] as $row) {
            $share = $tracked > 0 ? round(100 * $row['actual'] / $tracked) : 0;
            $message[] = '- ' . $this->md($row['customer']?->getName() ?? '–') . ': ' . $this->duration($row['actual'])
                . ' (' . ($share < 1 ? '<1' : (string) $share) . "\u{00A0}%)";
        }
        // the week as its ISO number of the year's ISO weeks (28 December is always in the year's last week), its dates
        $weeks = (int) (new \DateTimeImmutable($begin->format('o') . '-12-28'))->format('W');
        $message[] = '';
        $message[] = '**' . $t('weekly_targets.notify_week', ['%number%' => $number, '%weeks%' => (string) $weeks]) . '**: '
            . $this->format->date($begin) . ' – ' . $this->format->date($end);
        // the local date and time at the bottom: the ntfy Android app shows dates only in the phone's locale format
        $message[] = '';
        $message[] = '🕒 ' . $this->format->dateTime($dateTimeFactory->createDateTime());

        $env = static fn (string $name): string => (string) ($_SERVER[$name] ?? getenv($name) ?: '');
        $payload = [
            'topic' => $env('WEEKLY_TARGETS_NTFY_TOPIC') ?: 'kimai-weekly-targets',
            'title' => $title,
            // every line ends with two spaces, a hard break for the clients that join single lines as Markdown does
            'message' => implode("  \n", $message),
            'markdown' => true,
            'tags' => [$met < $count ? 'warning' : 'white_check_mark'],
            'priority' => 3,
        ];
        if (($icon = $env('WEEKLY_TARGETS_NTFY_ICON')) !== '') {
            $payload['icon'] = $icon;
        }
        if (($kimai = rtrim($env('WEEKLY_TARGETS_KIMAI_URL'), '/')) !== '') {
            $payload['click'] = $kimai . '/' . rawurlencode($locale) . '/reporting/weekly_targets?date=' . $begin->format('Y-m-d');
        }

        if ($input->getOption('dry-run')) {
            $output->writeln(json_encode($payload, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES));

            return Command::SUCCESS;
        }

        $url = rtrim($env('WEEKLY_TARGETS_NTFY_URL'), '/');
        if ($url === '') {
            $output->writeln('<error>WEEKLY_TARGETS_NTFY_URL is not set</error>');

            return Command::FAILURE;
        }
        $headers = ['Content-Type' => 'application/json'];
        if (($token = $env('WEEKLY_TARGETS_NTFY_TOKEN')) !== '') {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        try {
            // JSON publishing (POST to the server root): title and message can hold any UTF-8 text
            $response = $this->client->request('POST', $url, ['headers' => $headers, 'json' => $payload, 'timeout' => 15]);
            $status = $response->getStatusCode();
            if ($status >= 300) {
                $output->writeln(\sprintf('<error>ntfy answered %d: %s</error>', $status, $response->getContent(false)));

                return Command::FAILURE;
            }
        } catch (\Throwable $e) {
            $output->writeln('<error>ntfy notification failed: ' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }
        $output->writeln(\sprintf('Sent "%s" to topic %s (%d of %d targets met).', $payload['title'], $payload['topic'], $met, $count));

        return Command::SUCCESS;
    }

    /** Text shown as it is in ntfy's Markdown: its special characters escaped */
    private function md(string $text): string
    {
        return addcslashes($text, '\\`*_[]<>#|~');
    }

    /** Rounded to the minute, "2 h 40 min", "26 min", "4 h" (no-break space before the unit), with + or − when $signed */
    private function duration(?int $seconds, bool $signed = false): string
    {
        $seconds ??= 0;
        $sign = $seconds < 0 ? '−' : ($signed ? '+' : '');
        $minutes = (int) round(abs($seconds) / 60);
        $hours = intdiv($minutes, 60);
        $minutes %= 60;
        $parts = [];
        if ($hours > 0) {
            $parts[] = $hours . "\u{00A0}h";
        }
        if ($minutes > 0 || $hours === 0) {
            $parts[] = $minutes . "\u{00A0}min";
        }

        return $sign . implode(' ', $parts);
    }

}
