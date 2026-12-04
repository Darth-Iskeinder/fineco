{{-- Загрузка Kubik (04.12.2026): квадрат 2×2, тёмный кубик едет по кругу вправо, вниз,
     влево, вверх. Размер всего квадрата в px: <x-kubik-loader :size="40" />, для кнопки
     хватит 16. Стили .kubik-loader лежат обычным CSS в layouts/app.blade.php, не классами
     Tailwind, поэтому сборка public/build не нужна. --}}
@props(['size' => 40])
<span {{ $attributes->merge(['class' => 'kubik-loader']) }} style="--kl-size: {{ (int) $size }}px" role="status" aria-label="Загрузка">
    <span></span><span></span><span></span><span></span>
    <span class="kubik-loader-dot"></span>
</span>
