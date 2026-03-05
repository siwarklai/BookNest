<?php declare(strict_types=1);

namespace App\Service;

use App\Entity\Product;
use App\Entity\User;
use App\Repository\ProductRepository;
use App\Repository\ReadingSessionRepository;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Recommendation engine.
 *
 * Primary:  Python ML microservice (SVD collaborative filtering)
 *           running at http://127.0.0.1:8001/recommend/{userId}
 *
 * Fallback: PHP weighted scoring (used when ML service is unavailable)
 *   +3  per genre match with user's top genres
 *   +2  if the author matches a previously finished book's author
 *   +1.5 collaborative genre signal from similar readers
 *   +0.5 global popularity boost
 *   +1-5 average rating boost
 */
class RecommendationService
{
    private const ML_SERVICE_URL = 'http://127.0.0.1:8001';
    private const ML_TIMEOUT     = 2.0; // seconds — if Python is down, fall back fast

    public function __construct(
        private readonly ProductRepository        $productRepository,
        private readonly ReadingSessionRepository $readingSessionRepository,
        private readonly HttpClientInterface      $httpClient,
    ) {}

    // ------------------------------------------------------------------ //
    //  Public API                                                         //
    // ------------------------------------------------------------------ //

    /**
     * Returns up to $limit recommended books for the given user.
     * Tries the ML service first; falls back to PHP scoring.
     *
     * @return Product[]
     */
    public function getRecommendations(User $user, int $limit = 8): array
    {
        $userHasHistory = !empty($this->readingSessionRepository->getUserBookIds($user));
        $mlBooks = $this->fetchFromMlService($user->getId(), $limit, $userHasHistory);
        if ($mlBooks !== null) {
            return $mlBooks;
        }

        return $this->phpRecommendations($user, $limit);
    }

    /**
     * Returns reading stats summary for a given user.
     */
    public function getUserStats(User $user): array
    {
        $all      = $this->readingSessionRepository->findByUser($user);
        $finished = $this->readingSessionRepository->findFinishedByUser($user);
        $active   = $this->readingSessionRepository->findActiveByUser($user);
        $genreAffinity = $this->readingSessionRepository->getUserGenreAffinity($user);

        $totalPages = 0;
        foreach ($finished as $session) {
            $totalPages += $session->getBook()->getPageCount() ?? 0;
        }

        $avgRating  = 0.0;
        $ratedCount = 0;
        foreach ($finished as $session) {
            if ($session->getRating() !== null) {
                $avgRating += $session->getRating();
                $ratedCount++;
            }
        }
        if ($ratedCount > 0) {
            $avgRating /= $ratedCount;
        }

        return [
            'total_sessions' => count($all),
            'finished_books' => count($finished),
            'active_books'   => count($active),
            'total_pages'    => $totalPages,
            'genre_affinity' => $genreAffinity,
            'avg_rating'     => round($avgRating, 1),
            'sessions'       => $all,
            'finished'       => $finished,
            'active'         => $active,
        ];
    }

    // ------------------------------------------------------------------ //
    //  ML microservice                                                    //
    // ------------------------------------------------------------------ //

    /**
     * Call the Python SVD microservice.
     * Returns array of Product entities on success, null on any failure.
     * Also returns null when ML is using a generic popularity fallback and
     * the user already has reading history — in that case the PHP scorer
     * (which IS genre-aware) will do a better job.
     *
     * @return Product[]|null
     */
    private function fetchFromMlService(int $userId, int $limit, bool $userHasHistory = false): ?array
    {
        try {
            $response = $this->httpClient->request(
                'GET',
                sprintf('%s/recommend/%d?limit=%d', self::ML_SERVICE_URL, $userId, $limit),
                ['timeout' => self::ML_TIMEOUT]
            );

            if ($response->getStatusCode() !== 200) {
                return null;
            }

            $data      = $response->toArray();
            $algorithm = $data['algorithm'] ?? 'unknown';

            // If ML fell back to generic popularity AND the user has their own
            // reading history, let the PHP scorer run instead — it uses the
            // user's actual genre preferences which gives much better results.
            if ($algorithm === 'popularity_fallback' && $userHasHistory) {
                return null;
            }

            $books = [];
            foreach ($data['books'] ?? [] as $item) {
                $product = $this->productRepository->find($item['id']);
                if ($product) {
                    $books[] = $product;
                }
            }

            return empty($books) ? null : $books;

        } catch (TransportExceptionInterface $e) {
            return null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ------------------------------------------------------------------ //
    //  Genre relationship map                                            //
    //  When a user reads genre A, books in related genres get a bonus.  //
    //  Exact match still scores higher (+3) than related match (+1.5).  //
    // ------------------------------------------------------------------ //

    private const RELATED_GENRES = [
        'Fiction'            => ['Science Fiction', 'Literary Fiction', 'Contemporary', 'Historical Fiction', 'Fantasy'],
        'Science Fiction'    => ['Fiction', 'Fantasy', 'Dystopia', 'Thriller', 'Speculative Fiction'],
        'Fantasy'            => ['Science Fiction', 'Fiction', 'Adventure', 'Mythology', 'Young Adult'],
        'Mystery'            => ['Thriller', 'Crime', 'Detective', 'Suspense', 'Horror'],
        'Thriller'           => ['Mystery', 'Crime', 'Suspense', 'Horror', 'Action'],
        'Horror'             => ['Thriller', 'Mystery', 'Gothic', 'Supernatural'],
        'Romance'            => ['Contemporary', 'Fiction', 'Historical Fiction', 'Young Adult'],
        'Historical Fiction' => ['Fiction', 'History', 'Biography', 'Adventure', 'Classics'],
        'Biography'          => ['Memoir', 'History', 'Self-Help', 'Historical Fiction', 'Non-Fiction'],
        'Self-Help'          => ['Psychology', 'Personal Development', 'Business', 'Memoir', 'Non-Fiction'],
        'Psychology'         => ['Self-Help', 'Science', 'Philosophy', 'Biography', 'Non-Fiction'],
        'Philosophy'         => ['Psychology', 'History', 'Classics', 'Literary Fiction', 'Non-Fiction'],
        'Classics'           => ['Fiction', 'Literary Fiction', 'Philosophy', 'Historical Fiction'],
        'Adventure'          => ['Fantasy', 'Action', 'Science Fiction', 'Historical Fiction', 'Young Adult'],
        'Young Adult'        => ['Fantasy', 'Science Fiction', 'Fiction', 'Romance', 'Adventure'],
        'Crime'              => ['Mystery', 'Thriller', 'Detective', 'Suspense'],
        'Non-Fiction'        => ['Biography', 'History', 'Self-Help', 'Science', 'Memoir'],
        'Science'            => ['Non-Fiction', 'Psychology', 'History', 'Science Fiction'],
        'History'            => ['Non-Fiction', 'Biography', 'Historical Fiction', 'Philosophy'],
        'Memoir'             => ['Biography', 'Self-Help', 'Non-Fiction', 'History'],
        'Literary Fiction'   => ['Fiction', 'Classics', 'Philosophy', 'Poetry'],
        'Poetry'             => ['Literary Fiction', 'Classics', 'Philosophy'],
        'Dystopia'           => ['Science Fiction', 'Fantasy', 'Thriller', 'Fiction'],
        'Graphic Novel'      => ['Fiction', 'Fantasy', 'Science Fiction', 'Adventure'],
        'Business'           => ['Self-Help', 'Biography', 'Non-Fiction', 'Psychology'],
        'Contemporary'       => ['Fiction', 'Romance', 'Literary Fiction', 'Young Adult'],
    ];

    /**
     * Returns genres related to those the user has read.
     * Keys are genre names, values are the weighted strength of the relationship
     * (inherited from the user's affinity for the parent genre, scaled down).
     */
    private function buildRelatedGenreBonus(array $genreAffinity): array
    {
        $bonus = [];
        foreach ($genreAffinity as $readGenre => $count) {
            $related = self::RELATED_GENRES[$readGenre] ?? [];
            foreach ($related as $relatedGenre) {
                // Skip genres the user already reads directly — those get the
                // full exact-match bonus (+3) and don't need a related bonus
                if (isset($genreAffinity[$relatedGenre])) {
                    continue;
                }
                $bonus[$relatedGenre] = ($bonus[$relatedGenre] ?? 0) + $count;
            }
        }
        return $bonus;
    }

    // ------------------------------------------------------------------ //
    //  ML retrain trigger                                                //
    // ------------------------------------------------------------------ //

    /**
     * Ask the ML service to retrain its model in the background.
     * Called after any book is added, edited, or deleted so the
     * recommendation catalog stays up to date without a restart.
     * Fires-and-forgets — failure is silent (ML will self-heal on next train cycle).
     */
    public function triggerRetrain(): void
    {
        try {
            $this->httpClient->request(
                'POST',
                self::ML_SERVICE_URL . '/retrain',
                ['timeout' => 1.0]
            );
        } catch (\Throwable) {
            // ML service may be offline — safe to ignore
        }
    }

    // ------------------------------------------------------------------ //
    //  PHP fallback                                                       //
    // ------------------------------------------------------------------ //

    private function phpRecommendations(User $user, int $limit): array
    {
        $allBooks       = $this->productRepository->findAll();
        $alreadyReadIds = $this->readingSessionRepository->getUserBookIds($user);

        if (empty($alreadyReadIds)) {
            usort($allBooks, fn(Product $a, Product $b) =>
                $b->getFinishedReadsCount() <=> $a->getFinishedReadsCount()
            );
            return array_slice($allBooks, 0, $limit);
        }

        $genreAffinity    = $this->readingSessionRepository->getUserGenreAffinity($user);
        $finishedSessions = $this->readingSessionRepository->findFinishedByUser($user);
        $relatedGenreBonus = $this->buildRelatedGenreBonus($genreAffinity);

        $readAuthors = [];
        foreach ($finishedSessions as $session) {
            $author = $session->getBook()->getAuthor();
            if ($author) {
                $readAuthors[$author] = ($readAuthors[$author] ?? 0) + 1;
            }
        }

        $collaborativeGenres = $this->buildCollaborativeGenres($user, $finishedSessions);

        $scored = [];
        foreach ($allBooks as $book) {
            if (in_array($book->getId(), $alreadyReadIds)) {
                continue;
            }

            $score = 0.0;

            $bookGenre = $book->getGenre();
            // Exact genre match — highest signal
            if ($bookGenre && isset($genreAffinity[$bookGenre])) {
                $score += 3.0 * $genreAffinity[$bookGenre];
            }
            // Related genre match — e.g. user reads Fiction → Science Fiction gets a boost
            if ($bookGenre && isset($relatedGenreBonus[$bookGenre])) {
                $score += 1.5 * $relatedGenreBonus[$bookGenre];
            }
            // Collaborative signal from similar readers
            if ($bookGenre && isset($collaborativeGenres[$bookGenre])) {
                $score += 1.5 * $collaborativeGenres[$bookGenre];
            }

            $bookAuthor = $book->getAuthor();
            if ($bookAuthor && isset($readAuthors[$bookAuthor])) {
                $score += 2.0 * $readAuthors[$bookAuthor];
            }

            $score += 0.5 * $book->getFinishedReadsCount();

            $avgRating = $this->getAverageRating($book);
            if ($avgRating > 0) {
                $score += $avgRating;
            }

            $scored[] = ['book' => $book, 'score' => $score];
        }

        usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);

        return array_map(
            fn($item) => $item['book'],
            array_slice($scored, 0, $limit)
        );
    }

    private function buildCollaborativeGenres(User $user, array $myFinishedSessions): array
    {
        if (empty($myFinishedSessions)) {
            return [];
        }

        $myBookIds = array_map(fn($s) => $s->getBook()->getId(), $myFinishedSessions);
        $genres    = [];

        foreach ($myFinishedSessions as $mySession) {
            foreach ($mySession->getBook()->getReadingSessions() as $otherSession) {
                if ($otherSession->getReader()->getId() === $user->getId()) continue;
                if (!$otherSession->isFinished()) continue;

                foreach ($otherSession->getReader()->getReadingSessions() as $theirSession) {
                    if (!$theirSession->isFinished()) continue;
                    if (in_array($theirSession->getBook()->getId(), $myBookIds)) continue;

                    $genre = $theirSession->getBook()->getGenre();
                    if ($genre) {
                        $genres[$genre] = ($genres[$genre] ?? 0) + 1;
                    }
                }
            }
        }

        return $genres;
    }

    private function getAverageRating(Product $book): float
    {
        $ratings = [];
        foreach ($book->getReadingSessions() as $session) {
            if ($session->getRating() !== null) {
                $ratings[] = $session->getRating();
            }
        }
        return empty($ratings) ? 0.0 : array_sum($ratings) / count($ratings);
    }
}
