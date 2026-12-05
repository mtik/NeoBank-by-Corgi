@props(['cents'])
{{ ($cents < 0 ? '-' : '').'$'.number_format(abs($cents) / 100, 2) }}
