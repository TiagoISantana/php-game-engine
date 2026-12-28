<?php

declare(strict_types=1);

namespace GameEngine;

// Keep the original class names available to existing game.php files.
class_alias(Gameplay\FirstPersonController::class, FirstPersonController::class);
class_alias(Project\Project::class, Project::class);
class_alias(Project\ProjectRuntime::class, ProjectRuntime::class);
class_alias(Scene\Camera::class, Camera::class);
class_alias(Scene\Entity::class, Entity::class);
class_alias(Scene\GlobalLighting::class, GlobalLighting::class);
class_alias(Scene\Mesh::class, Mesh::class);
class_alias(Scene\Scene::class, Scene::class);
class_alias(Scene\TransformSnapshot::class, TransformSnapshot::class);
