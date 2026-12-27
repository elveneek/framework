<?php

// Use the real discovery and routing code without starting a session or connecting to a DB.
final class FormApp extends ElveneekCore
{
    public function __construct()
    {
        self::$instance = $this;
        $this->dynamicRoutes = ['GET' => [], 'POST' => []];
        $this->loadAndIncludeProject();
        $this->middlewaresCollection = [$this];
        $this->prepareAndCompileRoutes();
    }
}
