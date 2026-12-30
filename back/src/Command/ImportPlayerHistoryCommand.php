<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Action;
use App\Entity\Competition;
use App\Entity\Participation;
use App\Entity\Player;
use App\Enum\ActionStatus;
use App\Repository\ActionRepository;
use App\Service\Manager\ParticipationManager;
use App\Service\Notification\NotificationBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:import:player-history',
    description: 'Réimporte les actions historiques d\'un joueur existant depuis history.json',
)]
class ImportPlayerHistoryCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly NotificationBuilder $notificationBuilder,
        private readonly ParticipationManager $participationManager,
        private readonly ActionRepository $actionRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
        ->addArgument('playerName', InputArgument::REQUIRED, 'Nom du joueur dans history.json (ex: Axel)')
        ->addOption('username', null, InputOption::VALUE_OPTIONAL, 'Username du Player/User en BDD si différent du nom')
        ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Simule l\'import sans rien enregistrer en BDD');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $playerName = (string) $input->getArgument('playerName');
        $username = $input->getOption('username');
        $dryRun = (bool) $input->getOption('dry-run');

        $jsonPath = dirname(__DIR__, 2).'/import/history.json';
        if (!file_exists($jsonPath)) {
            $io->error("Fichier introuvable : $jsonPath");

            return Command::FAILURE;
        }

        $playerRepository = $this->entityManager->getRepository(Player::class);
        $player = $username ? $playerRepository->findOneBy(['username' => $username]) : $playerRepository->findOneBy(['displayName' => $playerName]);

        if (!$player) {
            $io->error('Player introuvable en BDD. Essaie avec --username=son_username.');

            return Command::FAILURE;
        }

        $data = json_decode((string) file_get_contents($jsonPath), true);
        $this->notificationBuilder->mute();

        $competitionRepository = $this->entityManager->getRepository(Competition::class);
        $participationRepository = $this->entityManager->getRepository(Participation::class);

        $imported = 0;
        $skipped = 0;

        foreach ($data['competitions'] as $compData) {
            $playerActions = array_filter(
                $compData['actions'] ?? [],
                static fn (array $a): bool => ($a['playerName'] ?? '') === $playerName
            );

            if (empty($playerActions)) {
                continue;
            }

            $competition = $competitionRepository->findOneBy(['joinCode' => $compData['joinCode']]);
            if (!$competition) {
                $io->warning("Competition {$compData['joinCode']} introuvable en BDD, ignorée.");
                continue;
            }

            $participation = $participationRepository->findOneBy([
                'player' => $player,
                'competition' => $competition,
            ]);

            if (!$participation) {
                $io->note("Participation de {$player->getDisplayName()} créée dans {$compData['name']}.");
                if (!$dryRun) {
                    $participation = new Participation();
                    $participation->setPlayer($player);
                    $participation->setCompetition($competition);
                    $this->entityManager->persist($participation);
                    $this->entityManager->flush();
                }
            }

            foreach ($playerActions as $actionData) {
                $dateAction = new \DateTimeImmutable($actionData['dateAction']);

                if ($participation) {
                    $exists = $this->actionRepository->findOneBy([
                        'participation' => $participation,
                        'description' => $actionData['description'],
                        'points' => $actionData['points'],
                        'dateAction' => $dateAction,
                    ]);

                    if ($exists) {
                        ++$skipped;
                        continue;
                    }
                }

                if ($dryRun) {
                    $io->text(sprintf('[DRY-RUN] %s | %S | %d pts | %s', $compData, $compData['joinCode'], $dateAction->format('Y-m-d'), $actionData['points'], $actionData['description']));
                } else {
                    $action = new Action();
                    $action->setParticipation($participation);
                    $action->setDescription($actionData['description']);
                    $action->setPoints($actionData['points']);
                    $action->setDateAction($dateAction);
                    $action->setStatus(ActionStatus::VALIDATED);
                    $this->entityManager->persist($action);
                }

                ++$imported;
            }
        }

        if (!$dryRun && $imported > 0) {
            $this->entityManager->flush();
        }

        $io->success(sprintf(
            '%d action(s) %s pour %s (%d doublon(s) ignoré(s)).',
            $imported,
            $dryRun ? 'à importer' : 'importée(s)',
            $player->getDisplayName(),
            $skipped
        ));

        return Command::SUCCESS;
    }
}
