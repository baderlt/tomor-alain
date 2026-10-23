<?php

namespace Database\Seeders;

use App\Models\Banner;
use App\Models\Category;
use App\Models\HomepageSection;
use App\Models\NotificationChannel;
use App\Models\Page;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        User::updateOrCreate(
            ['email' => 'admin@example.com'],
            ['name' => 'Store Administrator', 'password' => Hash::make('Admin@12345'), 'is_admin' => true, 'locale' => 'ar']
        );

        $categories = collect([
            ['slug' => 'natural-care', 'name_fr' => 'Soins naturels', 'name_ar' => 'العناية الطبيعية', 'name_en' => 'Natural care', 'image' => 'demo/category-care.svg'],
            ['slug' => 'gourmet', 'name_fr' => 'Épicerie fine', 'name_ar' => 'منتجات فاخرة', 'name_en' => 'Gourmet', 'image' => 'demo/category-gourmet.svg'],
            ['slug' => 'home-living', 'name_fr' => 'Maison', 'name_ar' => 'المنزل', 'name_en' => 'Home & living', 'image' => 'demo/category-home.svg'],
            ['slug' => 'gift-boxes', 'name_fr' => 'Coffrets cadeaux', 'name_ar' => 'علب الهدايا', 'name_en' => 'Gift boxes', 'image' => 'demo/category-gift.svg'],
        ])->mapWithKeys(function ($data, $index) {
            $category = Category::updateOrCreate(['slug' => $data['slug']], $data + [
                'description_fr' => 'Une sélection premium, choisie avec soin.',
                'description_ar' => 'تشكيلة راقية مختارة بعناية.',
                'description_en' => 'A premium collection, selected with care.',
                'is_active' => true, 'sort_order' => $index,
            ]);

            return [$data['slug'] => $category];
        });

        $products = [
            ['category' => 'gourmet', 'slug' => 'atlas-pure-honey', 'sku' => 'HNY-001', 'name_fr' => 'Miel pur de l’Atlas', 'name_ar' => 'عسل الأطلس الحر', 'name_en' => 'Pure Atlas honey', 'price' => 149, 'promo_price' => 129, 'image' => 'demo/product-honey.svg', 'featured' => true,
                'variants' => [['250g', '250 غ', '250g', 'HNY-250', 79, 20], ['500g', '500 غ', '500g', 'HNY-500', 129, 15], ['1kg', '1 كلغ', '1kg', 'HNY-1000', 229, 8]]],
            ['category' => 'natural-care', 'slug' => 'argan-ritual-oil', 'sku' => 'ARG-001', 'name_fr' => 'Huile d’argan rituel', 'name_ar' => 'زيت أركان للعناية', 'name_en' => 'Argan ritual oil', 'price' => 119, 'promo_price' => null, 'image' => 'demo/product-argan.svg', 'featured' => true,
                'variants' => [['50ml', '50 مل', '50ml', 'ARG-50', 79, 25], ['100ml', '100 مل', '100ml', 'ARG-100', 119, 18]]],
            ['category' => 'home-living', 'slug' => 'amber-candle', 'sku' => 'CND-AMB', 'name_fr' => 'Bougie Ambre doré', 'name_ar' => 'شمعة العنبر الذهبي', 'name_en' => 'Golden amber candle', 'price' => 189, 'promo_price' => 159, 'image' => 'demo/product-candle.svg', 'featured' => true],
            ['category' => 'gift-boxes', 'slug' => 'moroccan-discovery-box', 'sku' => 'BOX-MAR', 'name_fr' => 'Coffret découverte Maroc', 'name_ar' => 'علبة اكتشاف المغرب', 'name_en' => 'Moroccan discovery box', 'price' => 399, 'promo_price' => 349, 'image' => 'demo/product-box.svg', 'featured' => true],
            ['category' => 'gourmet', 'slug' => 'saffron-taliouine', 'sku' => 'SAF-001', 'name_fr' => 'Safran de Taliouine', 'name_ar' => 'زعفران تالوين', 'name_en' => 'Taliouine saffron', 'price' => 99, 'promo_price' => null, 'image' => 'demo/product-saffron.svg', 'featured' => false],
            ['category' => 'natural-care', 'slug' => 'orange-blossom-mist', 'sku' => 'BLM-100', 'name_fr' => 'Brume fleur d’oranger', 'name_ar' => 'رذاذ زهر البرتقال', 'name_en' => 'Orange blossom mist', 'price' => 89, 'promo_price' => null, 'image' => 'demo/product-mist.svg', 'featured' => false],
        ];

        foreach ($products as $index => $data) {
            $variants = $data['variants'] ?? [];
            $product = Product::updateOrCreate(['slug' => $data['slug']], [
                'category_id' => $categories[$data['category']]->id, 'sku' => $data['sku'],
                'name_fr' => $data['name_fr'], 'name_ar' => $data['name_ar'], 'name_en' => $data['name_en'],
                'description_fr' => 'Un produit authentique à la qualité irréprochable, préparé pour sublimer votre quotidien.',
                'description_ar' => 'منتج أصيل بجودة عالية، صُمم ليضيف لمسة مميزة إلى يومك.',
                'description_en' => 'An authentic, uncompromising product made to elevate the everyday.',
                'price' => $data['price'], 'promo_price' => $data['promo_price'], 'stock' => $variants ? 0 : 25,
                'has_variants' => ! empty($variants), 'is_featured' => $data['featured'], 'is_active' => true,
                'seo_title_fr' => $data['name_fr'].' | Maison Atlas', 'seo_title_ar' => $data['name_ar'].' | دار أطلس', 'seo_title_en' => $data['name_en'].' | Maison Atlas',
            ]);
            $product->images()->updateOrCreate(['path' => $data['image']], ['is_primary' => true, 'sort_order' => 0]);
            foreach ($variants as $sort => [$fr,$ar,$en,$sku,$price,$stock]) {
                $product->variants()->updateOrCreate(['sku' => $sku], ['name_fr' => $fr, 'name_ar' => $ar, 'name_en' => $en, 'price' => $price, 'stock' => $stock, 'is_active' => true, 'sort_order' => $sort]);
            }
        }

        Banner::updateOrCreate(['desktop_image' => 'demo/banner-desktop.svg'], [
            'mobile_image' => 'demo/banner-mobile.svg', 'title_fr' => 'L’essentiel, magnifié', 'title_ar' => 'الأصالة بلمسة راقية', 'title_en' => 'Everyday, elevated',
            'subtitle_fr' => 'Des produits authentiques, une expérience moderne.', 'subtitle_ar' => 'منتجات أصيلة وتجربة عصرية.', 'subtitle_en' => 'Authentic products, presented beautifully.',
            'button_text_fr' => 'Découvrir', 'button_text_ar' => 'اكتشف الآن', 'button_text_en' => 'Explore', 'button_link' => '/products',
            'position' => 'home_hero', 'is_active' => true, 'sort_order' => 0,
        ]);

        $settings = [
            'store_name' => 'Maison Atlas', 'currency' => 'MAD', 'currency_code' => 'MAD', 'primary_color' => '#d99a16', 'secondary_color' => '#ffbf2f', 'font_family' => 'Tajawal',
            'phone' => '+212 6 00 00 00 00', 'whatsapp' => '+212600000000', 'email' => 'bonjour@maison-atlas.test', 'address' => 'Casablanca, Maroc',
            'footer_text' => 'Produits authentiques, expérience premium et livraison partout au Maroc.',
            'announcement_text_ar' => 'توصيل في جميع انحاء الإمارات', 'announcement_text_en' => 'Fast delivery and cash on delivery across Morocco', 'announcement_text_fr' => 'Livraison rapide et paiement à la livraison partout au Maroc',
            'hero_title_fr' => 'L’essentiel, magnifié', 'hero_title_ar' => 'الأصالة بلمسة راقية', 'hero_title_en' => 'Everyday, elevated',
            'hero_subtitle_fr' => 'Une boutique pensée pour les belles choses.', 'hero_subtitle_ar' => 'متجر صُمم لكل ما هو جميل.', 'hero_subtitle_en' => 'A store made for beautiful things.',
            'default_meta_title' => 'Maison Atlas — Boutique premium', 'default_meta_description' => 'Découvrez une sélection premium de produits authentiques avec livraison au Maroc.',
            'instagram' => 'https://instagram.com/', 'facebook' => 'https://facebook.com/', 'tiktok' => 'https://tiktok.com/',
        ];
        foreach ($settings as $key => $value) {
            Setting::updateOrCreate(['key' => $key], ['group' => 'general', 'value' => $value, 'type' => str_contains($key, 'color') ? 'color' : 'text']);
        }

        foreach ([['featured', 'Produits vedettes', 'منتجات مميزة', 'Featured products', 10], ['categories', 'Catégories', 'التصنيفات', 'Categories', 20], ['latest', 'Nouveautés', 'وصل حديثاً', 'New arrivals', 30]] as [$key,$fr,$ar,$en,$sort]) {
            HomepageSection::updateOrCreate(['key' => $key], ['title_fr' => $fr, 'title_ar' => $ar, 'title_en' => $en, 'is_active' => true, 'sort_order' => $sort]);
        }

        foreach ([
            ['about', 'À propos', 'من نحن', 'About us', 'Maison Atlas rassemble des produits authentiques et utiles, présentés avec exigence.', 'دار أطلس تجمع منتجات أصيلة ومفيدة بعناية وجودة.', 'Maison Atlas brings together authentic, useful products with uncompromising presentation.'],
            ['privacy-policy', 'Politique de confidentialité', 'سياسة الخصوصية', 'Privacy policy', 'Nous utilisons vos données uniquement pour traiter vos commandes et répondre à vos demandes.', 'نستخدم بياناتك فقط لمعالجة طلباتك والرد على رسائلك.', 'We use your data only to process orders and answer your requests.'],
            ['terms', 'Conditions générales', 'الشروط والأحكام', 'Terms and conditions', 'Les commandes sont confirmées par téléphone et payables à la livraison sauf indication contraire.', 'يتم تأكيد الطلبات عبر الهاتف والدفع عند الاستلام ما لم يذكر خلاف ذلك.', 'Orders are confirmed by phone and paid on delivery unless stated otherwise.'],
        ] as [$slug,$fr,$ar,$en,$cfr,$car,$cen]) {
            Page::updateOrCreate(['slug' => $slug], ['title_fr' => $fr, 'title_ar' => $ar, 'title_en' => $en, 'content_fr' => $cfr, 'content_ar' => $car, 'content_en' => $cen, 'is_active' => true]);
        }

        foreach ([['cod', 'Cash on delivery', true], ['myfatoorah', 'MyFatoorah', false], ['stripe', 'Stripe', false], ['paypal', 'PayPal', false], ['moroccan_gateway', 'Moroccan gateway', false]] as [$code,$name,$active]) {
            PaymentMethod::updateOrCreate(['code' => $code], ['name' => $name, 'is_active' => $active, 'is_live' => false, 'settings' => []]);
        }

        NotificationChannel::firstOrCreate(
            ['code' => NotificationChannel::TWILIO_WHATSAPP],
            ['is_active' => false, 'settings' => []],
        );
    }
}
