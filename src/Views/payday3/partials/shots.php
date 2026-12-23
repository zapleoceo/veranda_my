<?php
declare(strict_types=1);
?>
<section class="pd3-card pd3-shots" id="pd3Shots" aria-labelledby="pd3ShotsHeading">
    <details class="pd3-shots__fold" id="pd3ShotsFold">
    <summary class="pd3-card__header" title="Время Вьетнама. Старые снимки без данных сверки не помечены как совпавшие.">
        <h3 id="pd3ShotsHeading">Снимки</h3>
        <span class="pd3-shots__status muted" id="pd3ShotsStatus" role="status"></span>
    </summary>
    <div class="pd3-shots__layout">
        <section class="pd3-shots__calendar" aria-label="Календарь снимков баланса">
            <div class="pd3-shots__monthbar">
                <h4 class="pd3-shots__month" id="pd3ShotsMonth" aria-live="polite"></h4>
                <div>
                    <button type="button" id="pd3ShotsPrev" aria-label="Предыдущий месяц">‹</button>
                    <button type="button" id="pd3ShotsNext" aria-label="Следующий месяц">›</button>
                </div>
            </div>
            <div class="pd3-shots__week" aria-hidden="true">
                <span>ПН</span><span>ВТ</span><span>СР</span><span>ЧТ</span><span>ПТ</span><span>СБ</span><span>ВС</span>
            </div>
            <div class="pd3-shots__days" id="pd3ShotsDays"></div>
            <div class="pd3-shots__legend">
                <span><i class="pd3-shot-mark pd3-shot-mark--daily"></i> Автоотправка 08:00</span>
                <span><i class="pd3-shot-mark"></i> Снимок</span>
                <span><i class="pd3-shot-mark pd3-shot-mark--diff"></i> Расхождение</span>
            </div>
        </section>
        <section class="pd3-shots__day" id="pd3ShotsDay" aria-labelledby="pd3ShotsDayTitle" hidden>
            <div class="pd3-shots__daytop">
                <div><p class="pd3-shots__label">Снимки за день</p><h4 id="pd3ShotsDayTitle"></h4>
                    <p class="muted" id="pd3ShotsCount"></p></div>
                <button type="button" id="pd3ShotsClose" aria-label="Скрыть снимки дня">×</button>
            </div>
            <div id="pd3ShotsList"></div>
        </section>
    </div>
    </details>
    <dialog class="pd3-shots__dialog" id="pd3ShotDialog" aria-labelledby="pd3ShotTitle">
        <div class="pd3-shots__dialogtop">
            <div><p class="pd3-shots__label">Снимок баланса</p><h4 id="pd3ShotTitle"></h4></div>
            <form method="dialog"><button type="submit" aria-label="Закрыть снимок">×</button></form>
        </div>
        <img id="pd3ShotImage" alt="Снимок итогового баланса">
        <p class="muted" id="pd3ShotError" hidden>Не удалось загрузить снимок.</p>
        <a id="pd3ShotOpen" target="_blank" rel="noopener noreferrer">Открыть оригинал ↗</a>
    </dialog>
</section>
