@props([
    'rows' => 6,
])

<div>
    @for ($i = 0; $i < $rows; $i++)
        <div class="flex h-[56px] items-center gap-3 px-4 md:h-[44px]">
            <div class="h-5 w-5 flex-none animate-pulse rounded bg-gray-200 motion-reduce:animate-none dark:bg-white/10"></div>
            <div class="h-3.5 flex-1 animate-pulse rounded bg-gray-200 motion-reduce:animate-none dark:bg-white/10"></div>
        </div>
    @endfor
</div>
