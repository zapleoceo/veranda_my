<div class="container">
    <div class="top-nav">
        <div class="nav-left">
            <div class="nav-title">
                <span class="ko-titlebar">КухняОнлайн
                    <button type="button" class="ko-sound" id="soundToggle" aria-label="Звук">🔊</button>
                </span>
            </div>
        </div>
        <div class="nav-mid">
            <span>Последнее обновление из Poster: <span id="lastSync"><?= htmlspecialchars($lastSyncLabel) ?></span></span>
            <span class="ko-refresh" title="Следующее обновление">
                <span class="ko-refresh-ring" aria-label="Следующее обновление">
                    <svg viewBox="0 0 36 36" aria-hidden="true">
                        <circle class="ko-refresh-track" cx="18" cy="18" r="15"></circle>
                        <circle class="ko-refresh-progress" id="refreshProgress" cx="18" cy="18" r="15"></circle>
                    </svg>
                    <span class="ko-refresh-text" id="refreshIn">10</span>
                </span>
            </span>
            <label>
                Цех:
                <select id="station">
                    <option value="all">Все</option>
                    <option value="kitchen">Кухня</option>
                    <option value="bar">Бар</option>
                </select>
            </label>
            <label style="display:flex;align-items:center;gap:6px">
                <input type="checkbox" id="useLogicalClose"<?= $useLogicalClose ? ' checked' : '' ?><?= \App\Infrastructure\Permissions::can('kitchen_online') ? '' : ' disabled' ?>>
                <span style="font-weight:900">УчитыватьВрЛогЗакр</span>
            </label>
        </div>
        <div class="nav-right"></div>
    </div>

    <div id="cards" class="cards"></div>
    <div id="empty" class="empty" style="display:none">ВСЕ ЗАКАЗЫ ВЫДАНЫ</div>
    <div class="ko-footer">
        Табло обновляется автоматически каждые 10 секунд. Крестик «✕» рядом с блюдом означает «Игнор».
    </div>
</div>

<script src="/assets/js/kitchen_online.js?v=20260516_slash"></script>
