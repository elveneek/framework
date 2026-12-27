<?php

function loadElveneek()
{
	require_once dirname(__DIR__) . '/core/core.php';
	require_once ROOT . '/app/App.php';

	return App::$instance ?? new App();
}
