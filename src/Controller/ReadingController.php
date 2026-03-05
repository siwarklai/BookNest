<?php

namespace App\Controller;

use App\Entity\ReadingSession;
use App\Repository\ProductRepository;
use App\Repository\ReadingSessionRepository;
use App\Service\RecommendationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[Route('/reading')]
final class ReadingController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ReadingSessionRepository $readingSessionRepo,
        private readonly ProductRepository $productRepo,
        private readonly RecommendationService $recommendationService,
        private readonly HttpClientInterface $httpClient,
    ) {}

    /**
     * Reading stats dashboard for the logged-in user.
     */
    #[Route('/stats', name: 'app_reading_stats', methods: ['GET'])]
    public function stats(): Response
    {
        $this->denyAccessUnlessGranted('ROLE_CUSTOMER');
        $user = $this->getUser();

        $stats = $this->recommendationService->getUserStats($user);
        $recommendations = $this->recommendationService->getRecommendations($user, 6);

        return $this->render('reading/stats.html.twig', [
            'stats'           => $stats,
            'recommendations' => $recommendations,
        ]);
    }

    /**
     * Start reading a book (creates a new session or returns the existing one).
     */
    #[Route('/start/{id}', name: 'app_reading_start', methods: ['GET'])]
    public function start(int $id): Response
    {
        $this->denyAccessUnlessGranted('ROLE_CUSTOMER');
        $user = $this->getUser();
        $book = $this->productRepo->find($id);

        if (!$book) {
            throw $this->createNotFoundException('Book not found.');
        }

        $existing = $this->readingSessionRepo->findByUserAndBook($user, $book);

        if (!$existing) {
            $session = new ReadingSession();
            $session->setReader($user);
            $session->setBook($book);
            $this->em->persist($session);
            $this->em->flush();
            $this->addFlash('success', 'Started reading "' . $book->getName() . '"!');
        } else {
            $this->addFlash('info', 'You already have a reading session for "' . $book->getName() . '".');
        }

        return $this->redirectToRoute('app_product_show', ['id' => $id]);
    }

    /**
     * Update progress (pages read) via AJAX or form submit.
     */
    #[Route('/progress/{id}', name: 'app_reading_progress', methods: ['POST'])]
    public function updateProgress(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_CUSTOMER');
        $user = $this->getUser();
        $book = $this->productRepo->find($id);

        if (!$book) {
            throw $this->createNotFoundException('Book not found.');
        }

        $session = $this->readingSessionRepo->findByUserAndBook($user, $book);
        if (!$session) {
            $this->addFlash('error', 'No reading session found. Please start reading the book first.');
            return $this->redirectToRoute('app_product_show', ['id' => $id]);
        }

        $pagesRead = (int) $request->request->get('pages_read', 0);
        $session->setPagesRead($pagesRead);

        $isAjax = $request->isXmlHttpRequest();
        if ($isAjax) {
            $this->em->flush();
            return new JsonResponse([
                'completion' => round($session->getCompletionPercent(), 1),
                'finished'   => $session->isFinished(),
                'pages_read' => $session->getPagesRead(),
            ]);
        }

        $this->em->flush();
        $this->addFlash('success', 'Reading progress updated!');
        return $this->redirectToRoute('app_product_show', ['id' => $id]);
    }

    /**
     * Rate a finished book.
     */
    #[Route('/rate/{id}', name: 'app_reading_rate', methods: ['POST'])]
    public function rate(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_CUSTOMER');
        $user = $this->getUser();
        $book = $this->productRepo->find($id);

        if (!$book) {
            throw $this->createNotFoundException('Book not found.');
        }

        $session = $this->readingSessionRepo->findByUserAndBook($user, $book);
        if (!$session || !$session->isFinished()) {
            $this->addFlash('error', 'You can only rate books you have finished.');
            return $this->redirectToRoute('app_reading_stats');
        }

        $rating = (int) $request->request->get('rating', 0);
        if ($rating < 1 || $rating > 5) {
            $this->addFlash('error', 'Rating must be between 1 and 5.');
            return $this->redirectToRoute('app_reading_stats');
        }

        $session->setRating($rating);
        $this->em->flush();

        $this->addFlash('success', 'Thanks for rating "' . $book->getName() . '"!');
        return $this->redirectToRoute('app_reading_stats');
    }

    /**
     * Mark a book as finished manually (legacy — kept for back-compat).
     */
    #[Route('/finish/{id}', name: 'app_reading_finish', methods: ['POST'])]
    public function finish(int $id): Response
    {
        $this->denyAccessUnlessGranted('ROLE_CUSTOMER');
        $user = $this->getUser();
        $book = $this->productRepo->find($id);

        if (!$book) {
            throw $this->createNotFoundException('Book not found.');
        }

        $session = $this->readingSessionRepo->findByUserAndBook($user, $book);
        if (!$session) {
            $this->addFlash('error', 'No reading session found for this book.');
            return $this->redirectToRoute('app_reading_stats');
        }

        $session->setFinished(true);
        $this->em->flush();

        $this->addFlash('success', 'Congratulations on finishing "' . $book->getName() . '"!');
        return $this->redirectToRoute('app_reading_stats');
    }

    /**
     * Mark a book as finished AND save the rating in one step.
     * This is called from the "Finished" modal on the shelf page.
     */
    #[Route('/finish-and-rate/{id}', name: 'app_reading_finish_rate', methods: ['POST'])]
    public function finishAndRate(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_CUSTOMER');
        $user = $this->getUser();
        $book = $this->productRepo->find($id);

        if (!$book) {
            throw $this->createNotFoundException('Book not found.');
        }

        $session = $this->readingSessionRepo->findByUserAndBook($user, $book);
        if (!$session) {
            $this->addFlash('error', 'No reading session found for this book.');
            return $this->redirectToRoute('app_reading_stats');
        }

        $rating = (int) $request->request->get('rating', 0);
        if ($rating < 1 || $rating > 5) {
            $this->addFlash('error', 'Please select a rating between 1 and 5 stars.');
            return $this->redirectToRoute('app_reading_stats');
        }

        $session->setFinished(true);
        $session->setRating($rating);
        $this->em->flush();

        // Tell the ML service to retrain so the new rating is factored in immediately
        try {
            $this->httpClient->request('POST', 'http://127.0.0.1:8001/retrain', ['timeout' => 1.0]);
        } catch (\Throwable) {
            // ML service may be offline — ignore, it will retrain on next startup
        }

        $this->addFlash('success', 'You finished "' . $book->getName() . '" — ' . $rating . '★. Great read!');
        return $this->redirectToRoute('app_reading_stats');
    }
}
