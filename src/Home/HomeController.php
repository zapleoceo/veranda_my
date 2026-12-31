<?php

declare(strict_types=1);

namespace App\Home;

use App\Afisha\AfishaStore;
use App\Delivery\Services\BusinessLunchMenu;
use App\Delivery\Services\DishStopService;
use App\Home\Content\Contacts;
use App\Home\Content\PageContent;
use App\Home\Content\Seo;
use App\Home\Content\VenueDirectory;
use App\Home\Content\WeeklyProgram;
use App\Home\I18n\Lang;
use App\Home\View\View;
use App\Infrastructure\Config;
use App\Infrastructure\Database;
use App\Services\MenuPublicService;

/**
 * Оркестрация публичной главной /home (RU/EN/VI).
 *
 * Тонкий контроллер: по локали собирает словарь Lang + доменные объекты
 * (контакты, афиша, «миры», копирайт, SEO) и отдаёт готовый HTML строкой.
 */
final class HomeController
{
    public function render(string $locale): string
    {
        date_default_timezone_set('Asia/Ho_Chi_Minh');

        $base = Config::baseUrl();
        $lang = new Lang($locale);

        $contacts = new Contacts();
        $content = new PageContent($lang);
        // Афиша недели из Telegram (если есть) — поверх стандартного расписания.
        $afisha = (new AfishaStore())->cardsFor(date('Y-m-d', strtotime('monday this week')), $locale);
        $program = new WeeklyProgram($lang, (int) date('w'), $contacts->reserve, $contacts->filmSchedule, $afisha); // 0=Вс..6=Сб
        $directory = new VenueDirectory($lang, $contacts);
        $seo = new Seo($lang, $locale, $base, $contacts);

        $view = new View(__DIR__ . '/../Views/home');

        return $view->render('page', [
            'lang' => $lang,
            'locale' => $locale,
            'seo' => $seo,
            'content' => $content,
            'contacts' => $contacts,
            'program' => $program,
            'worlds' => $directory->worlds(),
            'businessLunch' => $this->businessLunch($locale),
        ]);
    }

    private function businessLunch(string $locale): ?array
    {
        if (!BusinessLunchMenu::enabled()) return null;
        try {
            $db = Database::getInstance();
            $menu = new MenuPublicService($db, new DishStopService($db, businessLunch: true));
            return $menu->getBusinessLunch($locale);
        } catch (\Throwable) {
            return null;
        }
    }
}
