<?php

namespace App\Controller;

use App\Entity\Commande;
use App\Entity\CommandeItem;
use App\Entity\Product;
use App\Entity\ReadingSession;
use App\Form\CommandeType;
use App\Repository\CommandeRepository;
use App\Repository\ProductRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/commande')]
final class CommandeController extends AbstractController
{
    #[Route(name: 'app_commande_index', methods: ['GET'])]
    public function index(CommandeRepository $commandeRepository): Response
    {
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_FULLY');

        $user = $this->getUser();

        if ($this->isGranted('ROLE_ADMIN')) {
            $commandes = $commandeRepository->findBy([], ['createdAt' => 'DESC']);
        } elseif ($this->isGranted('ROLE_SUPPLIER')) {
            $commandes = $commandeRepository->findBySupplier($user);
        } elseif ($this->isGranted('ROLE_CUSTOMER')) {
            $commandes = $commandeRepository->findBy([], ['createdAt' => 'DESC']);
        } else {
            throw $this->createAccessDeniedException();
        }

        return $this->render('commande/index.html.twig', [
            'commandes' => $commandes,
        ]);
    }

    #[Route('/new', name: 'app_commande_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager, SessionInterface $session): Response
    {
        $this->denyAccessUnlessGranted('ROLE_CUSTOMER');

        $user = $this->getUser();
        $commande = new Commande();

        // Pre-fill name & email from the logged-in user
        $commande->setCustomerName($user->getFullName());
        $commande->setCustomerEmail($user->getEmail());

        $form = $this->createForm(CommandeType::class, $commande);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $cart = $session->get('cart', []);

            if (empty($cart)) {
                $this->addFlash('error', 'Your cart is empty!');
                return $this->redirectToRoute('app_product_index');
            }

            $productRepository = $entityManager->getRepository(Product::class);
            $readingSessionRepo = $entityManager->getRepository(ReadingSession::class);
            $skippedItems = [];

            foreach ($cart as $productId => $quantity) {
                $product = $productRepository->find($productId);
                if (!$product) {
                    $skippedItems[] = 'Unknown product (ID ' . $productId . ')';
                    continue;
                }
                if ($product->getStock() < $quantity) {
                    $available = $product->getStock();
                    if ($available > 0) {
                        // Partial: add what is available instead of skipping entirely
                        $quantity = $available;
                        $skippedItems[] = '"' . $product->getName() . '" — only ' . $available . ' left in stock (quantity adjusted)';
                    } else {
                        $skippedItems[] = '"' . $product->getName() . '" — out of stock (removed from order)';
                        continue;
                    }
                }

                $commandeItem = new CommandeItem();
                $commandeItem->setProduct($product);
                $commandeItem->setQuantity($quantity);
                $commandeItem->setUnitPrice($product->getPrice());

                $commande->addCommandeItem($commandeItem);
                $product->decreaseStock($quantity);

                $existing = $readingSessionRepo->findOneBy(['reader' => $user, 'book' => $product]);
                if (!$existing) {
                    $readingSession = new ReadingSession();
                    $readingSession->setReader($user);
                    $readingSession->setBook($product);
                    $entityManager->persist($readingSession);
                }
            }

            // Warn user about any stock adjustments
            foreach ($skippedItems as $warning) {
                $this->addFlash('warning', $warning);
            }

            // Don't save an empty order (all items were out of stock)
            if ($commande->getCommandeItems()->isEmpty()) {
                $this->addFlash('error', 'None of the items in your cart are currently in stock. Your cart has been cleared.');
                $session->remove('cart');
                return $this->redirectToRoute('app_product_index');
            }

            // Mark the order as paid/completed immediately — no external payment gateway
            $commande->setStatus('completed');
            $commande->calculateTotal();
            $entityManager->persist($commande);
            $entityManager->flush();

            // Clear cart
            $session->remove('cart');

            $this->addFlash('success', 'Payment successful! Your books have been added to your reading shelf.');
            return $this->redirectToRoute('app_reading_stats');
        }

        return $this->render('commande/new.html.twig', [
            'commande' => $commande,
            'form' => $form,
        ]);
    }

    #[Route('/cart', name: 'app_cart_show', methods: ['GET'])]
    public function showCart(SessionInterface $session, ProductRepository $productRepository): Response
    {
        $this->denyAccessUnlessGranted('ROLE_CUSTOMER');
        $cart = $session->get('cart', []);
        $cartItems = [];
        $total = 0;

        foreach ($cart as $productId => $quantity) {
            $product = $productRepository->find($productId);
            if ($product) {
                $subtotal = $product->getPrice() * $quantity;
                $cartItems[] = [
                    'product' => $product,
                    'quantity' => $quantity,
                    'subtotal' => $subtotal
                ];
                $total += $subtotal;
            }
        }

        return $this->render('commande/cart.html.twig', [
            'cartItems' => $cartItems,
            'total' => $total,
        ]);
    }

    #[Route('/cart/add/{id}', name: 'app_cart_add', methods: ['POST'])]
    public function addToCart(Product $product, Request $request, SessionInterface $session): Response
    {
        $this->denyAccessUnlessGranted('ROLE_CUSTOMER');
        $quantity = (int) $request->request->get('quantity', 1);

        if ($quantity <= 0) {
            $this->addFlash('error', 'Invalid quantity!');
            return $this->redirectToRoute('app_product_show', ['id' => $product->getId()]);
        }

        if ($product->getStock() < $quantity) {
            $this->addFlash('error', 'Not enough stock available!');
            return $this->redirectToRoute('app_product_show', ['id' => $product->getId()]);
        }

        $cart = $session->get('cart', []);
        $productId = $product->getId();

        if (isset($cart[$productId])) {
            $newQuantity = $cart[$productId] + $quantity;
            if ($product->getStock() >= $newQuantity) {
                $cart[$productId] = $newQuantity;
            } else {
                $this->addFlash('error', 'Not enough stock for total quantity!');
                return $this->redirectToRoute('app_product_show', ['id' => $product->getId()]);
            }
        } else {
            $cart[$productId] = $quantity;
        }

        $session->set('cart', $cart);
        $this->addFlash('success', 'Product added to cart!');

        return $this->redirectToRoute('app_product_index');
    }

    #[Route('/cart/remove/{id}', name: 'app_cart_remove', methods: ['POST'])]
    public function removeFromCart(Product $product, SessionInterface $session): Response
    {
        $this->denyAccessUnlessGranted('ROLE_CUSTOMER');
        $cart = $session->get('cart', []);
        $productId = $product->getId();

        if (isset($cart[$productId])) {
            unset($cart[$productId]);
            $session->set('cart', $cart);
            $this->addFlash('success', 'Product removed from cart!');
        }

        return $this->redirectToRoute('app_cart_show');
    }

    #[Route('/{id}', name: 'app_commande_show', methods: ['GET'])]
    public function show(Commande $commande): Response
    {
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_FULLY');
        if (!$this->isGranted('ROLE_ADMIN') && !$this->isGranted('ROLE_CUSTOMER')) {
            // Supplier: verify order contains at least one of their books
            if ($this->isGranted('ROLE_SUPPLIER')) {
                $user = $this->getUser();
                $hasBook = false;
                foreach ($commande->getCommandeItems() as $item) {
                    if ($item->getProduct()->getSupplier()?->getId() === $user->getId()) {
                        $hasBook = true;
                        break;
                    }
                }
                if (!$hasBook) {
                    throw $this->createAccessDeniedException();
                }
            } else {
                throw $this->createAccessDeniedException();
            }
        }

        return $this->render('commande/show.html.twig', [
            'commande' => $commande,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_commande_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, Commande $commande, EntityManagerInterface $entityManager): Response
    {
        $form = $this->createForm(CommandeType::class, $commande);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();

            $this->addFlash('success', 'Order updated successfully!');
            return $this->redirectToRoute('app_commande_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('commande/edit.html.twig', [
            'commande' => $commande,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_commande_delete', methods: ['POST'])]
    public function delete(Request $request, Commande $commande, EntityManagerInterface $entityManager): Response
    {
        if ($this->isCsrfTokenValid('delete'.$commande->getId(), $request->getPayload()->getString('_token'))) {
            // Restore stock for cancelled orders
            foreach ($commande->getCommandeItems() as $item) {
                $item->getProduct()->increaseStock($item->getQuantity());
            }

            $entityManager->remove($commande);
            $entityManager->flush();

            $this->addFlash('success', 'Order #' . $commande->getId() . ' deleted and stock restored.');
        } else {
            $this->addFlash('error', 'Invalid security token. The order was not deleted.');
        }

        return $this->redirectToRoute('app_commande_index', [], Response::HTTP_SEE_OTHER);
    }
}
