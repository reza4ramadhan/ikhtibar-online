<div class="py-8 text-center">
    <p class="text-lg text-gray-500 dark:text-gray-400">Buka <strong>{{ url('/masuk') }}</strong>, lalu masukkan kode:</p>
    <p class="mt-6 font-mono font-extrabold tracking-[0.3em] text-gray-950 dark:text-white" style="font-size: clamp(4rem, 14vw, 10rem); line-height: 1">{{ $exam->access_token }}</p>
    <p class="mt-6 text-gray-500 dark:text-gray-400">{{ $exam->title }}</p>
</div>
