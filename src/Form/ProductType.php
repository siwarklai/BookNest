<?php

namespace App\Form;

use App\Entity\Product;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;

class ProductType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, ['label' => 'Book Title'])
            ->add('author', TextType::class, [
                'label' => 'Author',
                'required' => false,
                'attr'     => ['placeholder' => 'e.g. George Orwell'],
            ])
            ->add('publishedYear', IntegerType::class, [
                'label'    => 'Published Year',
                'required' => false,
                'attr'     => ['placeholder' => 'e.g. 1984'],
            ])
            ->add('genre', TextType::class, [
                'label'    => 'Genre',
                'required' => false,
                'attr'     => [
                    'placeholder' => 'e.g. Fiction, Science Fiction, History…',
                    'list'        => 'genre-suggestions',
                ],
            ])
            ->add('pageCount', IntegerType::class, [
                'label'    => 'Number of Pages',
                'required' => false,
                'attr'     => ['placeholder' => 'e.g. 328'],
            ])
            ->add('price', NumberType::class, [
                'label' => 'Price ($)',
                'scale' => 2,
            ])
            ->add('stock', IntegerType::class, ['label' => 'Stock Quantity'])
            ->add('description', TextareaType::class, [
                'label'    => 'Description / Synopsis',
                'required' => false,
                'attr'     => ['rows' => 5, 'placeholder' => 'A short synopsis of the book…'],
            ])
            ->add('image', FileType::class, [
                'label'       => 'Cover Image',
                'mapped'      => false,
                'required'    => false,
                'constraints' => [
                    new File([
                        'maxSize'             => '5M',
                        'mimeTypes'           => ['image/jpeg', 'image/png', 'image/gif', 'image/webp'],
                        'mimeTypesMessage'    => 'Please upload a valid image file (JPEG, PNG, GIF, or WebP)',
                    ])
                ],
                'attr' => ['accept' => 'image/*']
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Product::class,
        ]);
    }
}

