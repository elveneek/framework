<?php

use Elveneek\Controls;
use Elveneek\BigControl;
use Elveneek\MarkupControl;
use Elveneek\SelectControl;
use Elveneek\ShowIfControl;
use Elveneek\SimpleControl;
use Elveneek\UploadControl;

Controls::add('small', SimpleControl::class, 'small.html');
Controls::add('image', UploadControl::class, 'upload.html');
Controls::add('file', UploadControl::class, 'upload.html');
Controls::add('big', BigControl::class, 'big.html');
Controls::add('select', SelectControl::class, 'select.html');
Controls::add('show_if', ShowIfControl::class, 'show_if.html');
Controls::add('end', MarkupControl::class, 'end.html');
Controls::add('legend', MarkupControl::class, 'legend.html');
Controls::add('checkbox', SimpleControl::class, 'checkbox.html');
Controls::add('date', SimpleControl::class, 'date.html');
Controls::add('text', SimpleControl::class, 'text.html');
Controls::add('lines', SimpleControl::class, 'lines.html');
Controls::add('edit', SimpleControl::class, 'edit.html');
Controls::add('check', SimpleControl::class, 'check.html');
Controls::add('money', SimpleControl::class, 'money.html');
Controls::add('cell_small', SimpleControl::class, 'cell_small.html');
Controls::add('cell_checkbox', SimpleControl::class, 'cell_checkbox.html');
