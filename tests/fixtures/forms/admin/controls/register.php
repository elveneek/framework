<?php

use Elveneek\Controls;
use Elveneek\SimpleControl;
use Tests\Forms\BadgeControl;
use Tests\Forms\PreparedControl;
use Tests\Forms\ProbeControl;
use Tests\Forms\SelectControl;

Controls::add('badge', BadgeControl::class, 'badge.html');
Controls::add('prepared', PreparedControl::class, 'prepared.html');
Controls::add('probe', ProbeControl::class, 'arguments.html');
Controls::add('select_table', SelectControl::class, 'select_table.html');
Controls::add('price', SimpleControl::class, 'price.html');
Controls::add('pair', SimpleControl::class, 'pair.html');
