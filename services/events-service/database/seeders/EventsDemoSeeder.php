<?php

namespace Database\Seeders;

use App\Enums\EventCategory;
use App\Enums\EventStatus;
use App\Enums\SectionCategory;
use App\Models\Event;
use App\Models\Organizer;
use App\Models\Section;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;

class EventsDemoSeeder extends Seeder
{
    public function run(): void
    {
        $organizers = [
            Organizer::query()->firstOrCreate(
                ['contact_email' => 'contact@sonicwave-events.test'],
                ['name' => 'SonicWave Live Productions'],
            ),
            Organizer::query()->firstOrCreate(
                ['contact_email' => 'ops@apexsports-league.test'],
                ['name' => 'Apex Sports Federation'],
            ),
            Organizer::query()->firstOrCreate(
                ['contact_email' => 'info@lumina-shows.test'],
                ['name' => 'Lumina Stage & Theater'],
            ),
        ];

        $eventsData = [
            [
                'organizer' => $organizers[0],
                'title' => 'Rock Sinfónico World Tour 2026',
                'description' => 'Concierto internacional con orquesta filarmónica de 60 músicos, sonido envolvente y producción audiovisual 360°.',
                'image_url' => '/images/events/rock-sinfonico.jpg',
                'category' => EventCategory::CONCERT,
                'venue_name' => 'Estadio Nacional Arena',
                'venue_address' => 'Av. Central 1450, Guayaquil',
                'starts_at' => now()->addDays(15)->setTime(20, 0),
                'ends_at' => now()->addDays(15)->setTime(23, 30),
                'sections' => [
                    ['name' => 'VIP Palco Escenario', 'category' => SectionCategory::VIP, 'price_cents' => 18500, 'rows_count' => 3, 'seats_per_row' => 10],
                    ['name' => 'Tribuna Preferencial', 'category' => SectionCategory::TRIBUNA, 'price_cents' => 9500, 'rows_count' => 4, 'seats_per_row' => 10],
                    ['name' => 'General Campo', 'category' => SectionCategory::GENERAL, 'price_cents' => 5500, 'rows_count' => 6, 'seats_per_row' => 10],
                ],
            ],
            [
                'organizer' => $organizers[0],
                'title' => 'Electro Pulse Festival',
                'description' => 'Tres escenarios al aire libre con DJs internacionales, show láser sincronizado y zona lounge.',
                'image_url' => '/images/events/electro-pulse.jpg',
                'category' => EventCategory::CONCERT,
                'venue_name' => 'Parque Metropolitano Sur',
                'venue_address' => 'Blvd. del Parque 800, Zona Sur',
                'starts_at' => now()->addDays(22)->setTime(18, 0),
                'ends_at' => now()->addDays(23)->setTime(2, 0),
                'sections' => [
                    ['name' => 'VIP Backstage Lounge', 'category' => SectionCategory::VIP, 'price_cents' => 14000, 'rows_count' => 3, 'seats_per_row' => 10],
                    ['name' => 'Tribuna Sunset', 'category' => SectionCategory::TRIBUNA, 'price_cents' => 7800, 'rows_count' => 5, 'seats_per_row' => 10],
                    ['name' => 'General Dancefloor', 'category' => SectionCategory::GENERAL, 'price_cents' => 4200, 'rows_count' => 7, 'seats_per_row' => 10],
                ],
            ],
            [
                'organizer' => $organizers[1],
                'title' => 'Final Copa Continental de Fútbol',
                'description' => 'Partido decisivo a encuentro único por el título continental con localidades numeradas y acceso preferencial.',
                'image_url' => '/images/events/copa-continental.jpg',
                'category' => EventCategory::SPORTS,
                'venue_name' => 'Estadio Monumental del Pacífico',
                'venue_address' => 'Av. del Deporte 3000, Guayaquil',
                'starts_at' => now()->addDays(30)->setTime(19, 30),
                'ends_at' => now()->addDays(30)->setTime(22, 0),
                'sections' => [
                    ['name' => 'Palco VIP Estadio', 'category' => SectionCategory::VIP, 'price_cents' => 24000, 'rows_count' => 3, 'seats_per_row' => 10],
                    ['name' => 'Tribuna Occidental', 'category' => SectionCategory::TRIBUNA, 'price_cents' => 11500, 'rows_count' => 5, 'seats_per_row' => 10],
                    ['name' => 'General Norte', 'category' => SectionCategory::GENERAL, 'price_cents' => 4800, 'rows_count' => 8, 'seats_per_row' => 10],
                ],
            ],
            [
                'organizer' => $organizers[1],
                'title' => 'Gran Premio Nocturno de Baloncesto',
                'description' => 'Juego de las estrellas con concurso de clavadas, show de medio tiempo y vista directa a duela.',
                'image_url' => '/images/events/gran-premio-baloncesto.jpg',
                'category' => EventCategory::SPORTS,
                'venue_name' => 'Coliseo Olímpico Central',
                'venue_address' => 'Calle Olímpica 420, Quito',
                'starts_at' => now()->addDays(35)->setTime(20, 0),
                'ends_at' => now()->addDays(35)->setTime(22, 30),
                'sections' => [
                    ['name' => 'Courtside VIP', 'category' => SectionCategory::VIP, 'price_cents' => 16500, 'rows_count' => 2, 'seats_per_row' => 10],
                    ['name' => 'Tribuna Baja', 'category' => SectionCategory::TRIBUNA, 'price_cents' => 7200, 'rows_count' => 4, 'seats_per_row' => 10],
                    ['name' => 'General Alta', 'category' => SectionCategory::GENERAL, 'price_cents' => 3200, 'rows_count' => 6, 'seats_per_row' => 10],
                ],
            ],
            [
                'organizer' => $organizers[2],
                'title' => 'Circo Acrobático Solis',
                'description' => 'Espectáculo contemporáneo de acrobacia aérea, música en vivo y escenografía inmersiva para toda la familia.',
                'image_url' => '/images/events/circo-solis.jpg',
                'category' => EventCategory::SHOW,
                'venue_name' => 'Gran Teatro Lumina',
                'venue_address' => 'Paseo de las Artes 110, Guayaquil',
                'starts_at' => now()->addDays(18)->setTime(19, 0),
                'ends_at' => now()->addDays(18)->setTime(21, 30),
                'sections' => [
                    ['name' => 'Platea VIP', 'category' => SectionCategory::VIP, 'price_cents' => 12000, 'rows_count' => 3, 'seats_per_row' => 10],
                    ['name' => 'Tribuna Central', 'category' => SectionCategory::TRIBUNA, 'price_cents' => 6800, 'rows_count' => 4, 'seats_per_row' => 10],
                    ['name' => 'General Galería', 'category' => SectionCategory::GENERAL, 'price_cents' => 3500, 'rows_count' => 4, 'seats_per_row' => 10],
                ],
            ],
            [
                'organizer' => $organizers[2],
                'title' => 'Noche de Stand-Up & Comedia',
                'description' => 'Gala especial con cuatro comediantes invitados en formato íntimo de teatro con servicio de mesa.',
                'image_url' => '/images/events/standup-comedia.jpg',
                'category' => EventCategory::SHOW,
                'venue_name' => 'Auditorio Plaza Norte',
                'venue_address' => 'Av. Cultura 550, Quito',
                'starts_at' => now()->addDays(25)->setTime(21, 0),
                'ends_at' => now()->addDays(25)->setTime(23, 0),
                'sections' => [
                    ['name' => 'Mesa VIP Frente', 'category' => SectionCategory::VIP, 'price_cents' => 6500, 'rows_count' => 2, 'seats_per_row' => 10],
                    ['name' => 'Tribuna Teatro', 'category' => SectionCategory::TRIBUNA, 'price_cents' => 3800, 'rows_count' => 3, 'seats_per_row' => 10],
                    ['name' => 'General Balcón', 'category' => SectionCategory::GENERAL, 'price_cents' => 2200, 'rows_count' => 4, 'seats_per_row' => 10],
                ],
            ],
        ];

        foreach ($eventsData as $item) {
            $event = Event::query()->updateOrCreate(
                ['title' => $item['title']],
                [
                    'organizer_id' => $item['organizer']->id,
                    'description' => $item['description'],
                    'image_url' => $item['image_url'],
                    'category' => $item['category']->value,
                    'venue_name' => $item['venue_name'],
                    'venue_address' => $item['venue_address'],
                    'starts_at' => $item['starts_at']->utc(),
                    'ends_at' => $item['ends_at']->utc(),
                    'status' => EventStatus::PUBLISHED->value,
                ],
            );

            foreach ($item['sections'] as $sec) {
                Section::query()->updateOrCreate(
                    ['event_id' => $event->id, 'name' => $sec['name']],
                    [
                        'category' => $sec['category']->value,
                        'price_cents' => $sec['price_cents'],
                        'currency' => 'USD',
                        'rows_count' => $sec['rows_count'],
                        'seats_per_row' => $sec['seats_per_row'],
                    ],
                );
            }
        }

        if (! app()->environment('testing')) {
            Cache::increment('events:catalog:version');
            Artisan::call('events:sync-seats');
        }
    }
}
