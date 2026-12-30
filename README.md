# PHP Game Engine

The engine runs a resizable OpenGL 4.1 window with a perspective camera, keyboard input, and an FPS display. It requires PHP 8.1 or later with the PHP-GLFW (`glfw`) extension and Composer.

Open the [HTML engine manual](documentation/index.html) for editor workflows, PHP examples, and export steps. See [Feature coverage](FEATURES.md) for the current 3D, physics, animation, audio, and game UI capabilities.

```sh
composer install
php main.php
```

The editor opens in a maximized window with a cube on an infinite perspective grid. Press **F11** to maximize or restore the window. On macOS, **Control+Cmd+F** also works. Use **+ Add → Cube** in the top bar to place another cube on the grid. The red and blue lines mark the X and Z axes.

Click **Exit** next to **Play**, press **Esc** from the scene editor, or click the window close button to quit. The editor prompts you to **Save**, **Don't Save**, or **Cancel** if the project has unsaved changes. For a new project, **Save** asks for a project folder before closing the editor.

## Projects and play testing

Use **Project → New Project** to save the current scenes into a project folder. Type or paste a path and click **Create**. On macOS, **Project → Open Project** opens a file browser where you select the project's `project.json`. If the system picker is unavailable, enter the project folder or file path in the editor. Use **Project → Save Project** or **Cmd/Ctrl+S** to save edits.

Click **Play** or press **F5** to run the current scene, including unsaved edits. The game gets its own copy of the scenes, with the editor grid and gizmos hidden. The starter game captures the mouse for first-person look. Use **WASD** or the arrow keys to walk and strafe relative to where you are looking. Press **Tab** to release the mouse. Click the game view or press **Tab** again to recapture it. Press **F8** or **Esc** to return to editing, or release the mouse and click **Stop**.

To choose the game camera, select a camera and use **Project → Set Game Camera**. The runtime otherwise uses the scene's first camera or its default view. Use **Project → Set Start Scene** to choose which scene opens when you launch the saved project from the terminal.

```sh
php main.php --new "projects/My Game"
php main.php "projects/My Game"
php runtime.php "projects/My Game"
```

Edit the project's `game.php` to change gameplay. It returns a callback that receives a `ProjectRuntime`, the current `Input`, and the frame delta in seconds. Call `$game->scene()` to get the running scene, `$game->scene()->findEntity('Cube')` to find an object by name, or `$game->switchScene('Scene 2')` to change scenes. **Play** and `runtime.php` execute the project's PHP game script.

Startup code can use `$game->editorStartScene()` to honor the editor's selection before redirecting to a title screen. In standalone runs this method returns `null`.

### Export a playable build

Open your project and choose **Project → Export Build**. Select **Platform**, set **App Name**, and use **Choose Icon** to select the artwork. Click **Export** and select a destination folder. Use **Save Project** after exporting to remember each platform's settings.

Exported games open fullscreen on the primary monitor. The FPS counter and F3 frame profiler are disabled in builds.

The exporter includes assets referenced by the scenes and literal file paths in the game's PHP scripts. When a script builds a path dynamically, add its possible files to `export-assets.json` at the project root. The manifest is a JSON array of project-relative file or folder paths. Use individual files to keep the build small. Include companion files for models or other assets that your game loads directly at runtime.

#### macOS

Double-click the finished `.app` in Finder to play without opening Terminal. The app name sets the bundle name and game window title. App icons accept ICNS, PNG, and JPEG. PNG and JPEG icons are center-cropped and converted to ICNS. **Use Default** restores the macOS icon.

The app keeps its build files in `Contents/Resources/bin`. Use **Show Package Contents** in Finder to see them.

- `launch.sh` prepares the packaged runtime when the app opens.
- `engine.phar` contains the engine, startup code, and PHP dependencies in one executable PHP archive.
- `game.tar.gz` contains the scenes, scripts, and assets.
- `php-runtime.tar.gz` contains the PHP executable, extensions, and native libraries.
- `AppIcon.icns` contains the custom app icon when selected.

The export includes current scene edits and files linked from the Inspector. Use **Apply** on any open script edits before exporting. Keep files that PHP scripts load directly inside the project and use project-relative paths.

Exports minify the bundled PHP code, including `game.php`, attached scripts, and PHP stored in scenes. Minification preserves PHPDoc, license notices, and literal text. Scripts that use `__LINE__` or `__halt_compiler()` retain their original bytes. The editor keeps the original source.

On first launch, the app extracts the game and PHP runtime into a build-specific directory under `~/Library/Application Support/PHP Game Engine/Builds`. Later launches reuse that directory, including files the game writes there. Move the entire `.app` bundle together. The build runs on macOS with the CPU architecture and minimum macOS version supported by the bundled binaries. The build machine needs PHP-GLFW, PHP's Phar extension, and the Xcode Command Line Tools.

To export the saved project from the terminal, specify a path for the app. The export uses the saved app name and icon.

```sh
php main.php --export "projects/FPS Arena" "builds/FPS Arena.app"
```

#### Windows and Linux

Select **Choose PHP Runtime** and point it at a portable PHP 8.1+ distribution built for the target. Its root contains `php.exe` on Windows or `php` on Linux, along with its PHP-GLFW extension, Phar, zlib, and native dependencies. Include a `php.ini` at that root when PHP-GLFW needs to be loaded dynamically. Set `extension_dir` and load the extension using paths relative to the runtime folder. The exporter copies this folder into `bin/runtime`. Linux also searches `bin/runtime/lib` for native libraries.

- **Windows** produces a folder with `<app-name>.exe` and `bin`. Double-click the executable. The launcher uses the app name and embeds the icon. Select an ICO file or convert a PNG or JPEG with PHP GD on the build host. Building the launcher requires MinGW-w64 for the supplied x86 or x64 runtime. On macOS, install it with `brew install mingw-w64`. The exporter finds it in standard Homebrew installations or on the system `PATH`.
- **Linux** produces a folder with `Play`, `Install Desktop Entry`, and `bin`. Run `./Play` or run `./"Install Desktop Entry"` to add the app name and icon to your application menu. Choose a PNG or use PHP GD to convert a JPEG. Run the installer again after moving the folder so the menu entry uses the new location. If the transfer drops Unix permissions, run `chmod +x Play "Install Desktop Entry" bin/runtime/php` first.

These builds package the minified engine and game in `bin`. Writable game files live in a build-specific directory under local app data on Windows or the XDG data directory on Linux.

Windows exports include an OpenAL DLL matching the PHP runtime's architecture. For audio, use a PHP distribution with FFI and its DLL dependencies. The exporter enables FFI in the copied `bin/runtime/php.ini` when it finds `php_ffi.dll` in the runtime's `ext` folder or beside `php.exe`.

In the editor, choose the folder that will contain the build. The editor creates a new folder such as `FPS Arena Windows` and adds a number when a previous build already uses that name. The terminal command takes the full path for the new build.

```sh
php main.php --export "projects/FPS Arena" "builds/FPS Arena Windows" windows "/path/to/windows-php"
php main.php --export "projects/FPS Arena" "builds/FPS Arena Linux" linux "/path/to/linux-php"
```

## Input Map

Open **Project → Input Map** and select an action. Click **Add Key** and press a key, or click **Detect Pad** and press a button, pull a trigger, or move a stick. **Choose Pad** lets you select a controller control without a connected device. Each action can have multiple bindings. Use **Remove** to remove an individual binding, **Reset** to restore a built-in action's defaults, or **+ Action** to define an action for your PHP scripts.

Controllers that GLFW recognizes use a shared layout. The menu shows button names in Xbox, PlayStation, and Nintendo order. For example, the bottom face button is **A**, **Cross**, or **B** depending on the controller. The starter controls use WASD, arrow keys, the left stick, or the D-pad to move, and the mouse or right stick to look.

Click **Apply** to test changes in Play mode. Use **Save Project** to keep them and use them in `runtime.php`.

In `game.php` or a node script, use `$input->isActionJustPressed('jump')` to react once when a mapped action starts. Use `isActionPressed()` for held inputs, `isActionJustReleased()` for releases, and `getActionStrength()` for an analog value from `0.0` to `1.0`.

## Audio

Scroll the **+ Add** menu to **AudioStreamPlayer**, **AudioStreamPlayer2D**, or **AudioStreamPlayer3D**. Select the node and use **Choose Audio File** in the Inspector. New editor audio nodes have **Autoplay** enabled. Press **F5** to hear the assigned file. **Loop**, **Volume dB**, and **Pitch Scale** are in the same Inspector section.

- **AudioStreamPlayer** plays without distance attenuation and preserves stereo. Use it for music, narration, and interface sounds.
- **AudioStreamPlayer2D** pans and attenuates relative to the center of the game viewport. Its world X and Y coordinates and maximum distance are measured in viewport pixels.
- **AudioStreamPlayer3D** pans relative to the active camera, with distance attenuation in world units. **Unit Size** sets the reference distance, and **Max Distance** fades the sound to silence at the chosen limit.

Set **Max Distance** to `0` to remove the range cutoff on a spatial player.

Open **Project → Audio Buses** to add mixer channels such as **Music** and **Effects**. Set each channel's level, **Mute**, **Solo**, or **Send** destination. Click **Apply**, then select a channel from the player's **Bus** button in the Inspector. **Master** controls the output, and players assigned to a removed channel use Master. Save the project to keep the bus layout and stream assignments. Files inside the project use relative paths, while external files stay linked to their original locations.

PHP scripts can call `$player->play()`, `$player->stop()`, and `$player->isPlaying()`. Connect to the player's `finished` signal to respond to natural completion. Change levels during gameplay with `$game->audioBuses()->setVolumeDb('Music', -6.0)`. The runtime restarts autoplay sources on scene entry, and **F6** pauses or resumes audio with the game.

The Inspector and drag and drop accept **MP3, AAC, Ogg, WAV, and FLAC**, plus M4A, Opus, AIFF, and CAF. AAC files can also use the `.acc` extension. Playback uses PHP FFI and OpenAL. macOS tries Core Audio first. Windows and Linux read 8-bit and 16-bit PCM WAV directly. For files the native reader cannot decode, install FFmpeg on `PATH` or put its executable beside PHP. For a standalone Windows or Linux export, include FFmpeg in the portable PHP runtime folder to ship it with the game.

Use `GameEngine\Audio\PcmSound::load($absolutePath)` to decode a file from PHP. The result exposes PCM bytes, sample rate, channel count, and bit depth. Pass `spatial: true` for mono samples. Audio players call this decoder automatically and load samples into memory when playback starts.

## Built-in PHP editor

Select a node and click **New PHP Script** in the **Inspector**. The editor opens a callback template with syntax highlighting, line numbers, clipboard shortcuts, and undo and redo. Use **Check** for syntax diagnostics and **Apply** or **Cmd/Ctrl+S** to attach the code. New node scripts are saved in the project manifest when you save the project.

Use **Edit PHP Script** to reopen an attachment or **Clear** to detach it. Existing file-backed attachments open their linked PHP file in the editor. **Project → Edit game.php** opens the project-wide callback. Save applies those file edits to disk.

Double-click a `.php` file in **FileSystem** to open it in the built-in PHP editor. This works for settings files and class definitions too. Use **Apply** or **Cmd/Ctrl+S** to save the file in place.

For a rotating cube, enter this code in its PHP editor.

```php
<?php

use GameEngine\Input;
use GameEngine\Project\ProjectRuntime;
use GameEngine\Scene\Entity;

return static function (Entity $node, ProjectRuntime $game, Input $input, float $deltaTime): void {
    $node->rotation->y = $node->rotation->y + $deltaTime;
};
```

**Play** and `runtime.php` call the existing `game.php` callback first, then each attached script in the active Scene Tree. Each node loads its own callback on its first active frame, so scripts can keep per-node state in closures. Use `require_once` for shared named classes and functions.

Use `$game->projectDirectory()` to resolve project assets from a script stored in the manifest. File-backed links inside the project use paths relative to the project folder.

## Reusable scenes, groups, and signals

Use **Project → Instance Scene** and select a source from **Scenes**. The instance root has its own transform, and its children come from the source scene. **Project → Inherit Scene** creates a variant of the active scene that can add local nodes and set its own lighting. Select a linked child and use **Edit Source Scene** to change the shared nodes. Editing the source updates its instances and variants when they reopen or run.

Edit a node's groups with the **Groups** field in the Inspector. Scripts can use `$scene->nodesInGroup('actors')` to query membership, `$node->connect('activated', $listener)` to subscribe, and `$node->emitSignal('activated', $value)` or `$scene->emitToGroup('actors', 'activated', $value)` to send events. Area3D exposes `body_entered` and `body_exited` through the same signal API.

`$game->instantiateScene('Scene 2', 'Enemy 1', $parent)` spawns a stored scene under the optional parent. Use paths such as `$scene->findNode('/Enemy 1/Hitbox')` to find nodes inside an instance. Instances have independent transforms and script state and share immutable mesh and material resources.

### Visual events

Select a node and open **Inspector → Node Tools / Visual Events → Visual Events**. Add a rule and choose an event, an action, and any target or values. Click a rule to edit it. **Apply** commits the draft as one undo step.

Events can run on scene entry or spawn, each frame, on a mapped input press, on a timer, or on a node signal. The signal picker lists Area3D events, animation and audio completion, visual tween completion, and individual overlay controls. Actions can move or tween a node, play audio or animation, trigger an AnimationTree, change light energy, show or hide overlays, switch cameras, send signals, switch scenes, or spawn a scene instance. A Skeleton3D rule can retarget named-bone rotations after the scene's animation update.

To blink a lamp, select the light and add **Repeat on a Timer → Toggle Light Energy**. Use a one-second interval and select **This Node** as the target. Enter the light's energy while on. To animate a gate, add **Body Entered → Set or Tween Rotation** on its Area3D and choose the gate as the target. Add a **Body Exited** rule with the closed rotation. A new visual transform action takes over the same property from an active visual tween.

Save the project to keep the rules. **Play** runs them with the scene's PHP scripts. Use the built-in PHP editor for custom behavior and data. [Visual events in the manual](documentation/index.html#visual-events)

## Materials and shaders

Select a mesh and click **New Material** or **Edit Material** in its Inspector. Set its color, roughness, metallic response, and emission. With the material dialog open, **Cmd/Ctrl+C** copies the material resource and **Cmd/Ctrl+V** reuses it on a different node. Save the project to persist assigned materials.

Click **Load Texture**, choose a PNG, JPEG, BMP, or GIF image, and click **Apply** to use it as the object's albedo. Animated GIFs use the first frame. The color controls tint the image, and **Clear Texture** restores the solid material color. Models with UV coordinates use their authored mapping. Other meshes use box projection. Images inside the project save as relative paths, and external images stay linked to their original locations.

After assigning a texture, use **Texture UVs** to set the U and V scale, offset, and wrap mode.

**Visual Shader** opens a graph with color, albedo, world position, time, sine, noise, multiply, mix, and output nodes. Drag cards to place them. Click an output port and then an input port to connect them. Click a connected input with no output selected to disconnect it. Select a Color node and press **Enter** to edit its RGB value. Apply the graph and then apply the material.

**GLSL** opens the shader source editor. A material shader receives the tinted albedo, including any assigned texture, and returns a color for the material lighting pass.

```glsl
vec3 surface(vec3 albedo, vec3 world, vec3 normal, float time) {
    return albedo * (0.7 + 0.3 * sin(world.y * 12.0 + time));
}
```

## Terrain, environment, and particles

**+ Add → Terrain** opens a heightfield generator with shape, samples, spacing, height scale, and optional matching static collision. **+ Add → Plane** creates a tiled plane with the same collision option. PHP code can construct additional terrain meshes with `Mesh::heightField($rows, $spacing)`, where each row contains height samples along X.

Choose **Add → Fog** to add distance fog to the current scene and open the **Lighting** tab. Adjust **Fog density** and **Fog color** to preview changes live. Set density to zero to turn fog off. Adding fog enables scene lighting if needed. Play mode uses the current settings. Save the project to use them in the standalone game.

Scroll the **Lighting** tab to **Screen-space lighting** and **World-space lighting**. Set an effect's strength above zero to enable it. Save the project to use the settings in Play and exports.

- **SSR** traces reflections across the current viewport. Lower a material's roughness and raise metallic for stronger reflections. **SSR distance** sets the trace length in world units.
- **SSAO** adds contact shading around corners and between nearby surfaces. **SSAO radius** sets the world-space neighborhood.
- **SSIL** adds diffuse color from nearby lit surfaces visible to the camera. **SSIL radius** sets its world-space neighborhood.
- **SDFGI** traces one diffuse bounce through a signed distance field built from nearby scene meshes, including surfaces outside the camera view. Material colors, emission, and scene lighting are cached in directional probes. **SDFGI range** sets the half-width of the camera-centered volume in world units. The 32³ field rebuilds in short slices across frames while the previous field remains visible. On first enable, the effect appears when the initial field is ready. Skinned meshes, rigid bodies, and nodes in the `no_sdfgi` group receive lighting without contributing geometry to the field.

Use **Post-processing** to adjust bloom and vignette. SSR, SSAO, and SSIL work independently in each perspective viewport.

**+ Add → GPU Particles** adds a looping emitter. The Inspector controls the amount, lifetime, speed, and point size. Particle positions and fades are evaluated by the GPU in the viewport and runtime.

Use **Node Tools / Visual Events** on a particle emitter to choose **Point**, **Flame**, or **Ember** and set the color. Use it on a camera for its vertical field of view or on a light to restrict the light to the scene's lighting volume. **Project → Environment Options** sets that volume's world bounds and brightness and blends a second sky image with the first.

### Scene lights and mesh visibility

Scroll the **+ Add** menu to **DirectionalLight3D**, **OmniLight3D**, or **SpotLight3D**. Set energy and RGB in the Inspector. Omni and spot lights have a range in world units. Rotate a spot to aim it and set its cone with **Spot Angle Deg**. The renderer supports 16 scene lights plus the environment sun. Real-time shadow maps are generated for the environment sun.

Mesh nodes use `MeshInstance3D`. Set **Range Start** and **Range End** in the Inspector to limit visibility by camera distance. A zero end distance leaves the far range open. Use **Node Tools / Visual Events → Mesh LOD Levels** to select a simpler mesh from the scene and set its start distance. The PHP equivalent is `$meshNode->addLod(18.0, $lowDetailMesh)`. Each viewport chooses its mesh by distance and culls meshes outside its frustum. The shared sun shadow map uses base meshes that are within the visibility range of any open view.

## Animation and rigs

Choose **+ Add → Animated Rig** and press **F5** to see weighted bone skinning and blended keyframe animation. Its Scene Tree contains a `Skeleton3D`, two `Bone3D` nodes, a `SkinnedMesh3D`, an `AnimationPlayer`, and an `AnimationTree`. Add individual animation and skeleton nodes from the **Add** menu.

Use **+ Add → Import Asset** or drop a rigged **.blend** or **.dae** into the viewport. Expand the imported root in the Scene Tree to find the skeleton, bones, and skinned meshes. The importer adds an **AnimationPlayer** with the source clips and an **AnimationTree** with one state per clip. Select the player and click **Open Timeline** to scrub or edit keys. Use **Open Animation Graph** on the tree to preview a clip, connect states, or build a blend space. Save the project to keep the rig and clips for Play and export.

The first imported clip plays once in Play mode by default. To drive the rig through the graph in Play mode, toggle **Disabled** to **Enabled** in the graph and click **Apply**. Use **Loop** in the timeline to repeat a clip. `.blend` armatures and actions require Blender. `.dae` rigs use Assimp.

### AnimationPlayer timeline

Select an **AnimationPlayer** in the Scene Tree and choose **Open Timeline** in the Inspector. The clip picker opens an existing clip. Use **+ Clip** to make one, or **Manage** to rename, duplicate, or delete the selected clip. **Len**, **Loop**, and **Autoplay** control its playback.

Click **+ Track** and choose a node or bone and its position, rotation, or scale. Click the ruler to place the playhead, then click **+ Key** to capture the preview pose for the selected track. Select a key to edit its time or X, Y, and Z values at the bottom. Rotation values appear in degrees. Drag a diamond to change its time, or press **Delete** to remove it. Removing a track's last key removes the track. Use **Target** to change a track's node and keep its keys.

Use **Play** or **Space** to preview, and **Frame** to center the rig or selected track target. Drag or scroll in the preview to change the view. Scroll over the ruler to zoom and hold **Shift** while scrolling to pan. The **Snap 30** toggle aligns pointer edits to 30 fps. Click **Apply** to commit or **Cancel** to discard the draft. Preview poses are isolated from the scene's authored transforms. Save the project to persist the clip edits.

### AnimationTree graph

Select an **AnimationTree** and choose **Open Animation Graph**. Pick its AnimationPlayer from the player button. **+ State** makes a clip state. **+ Blend** makes a 1D blend space whose points and clip assignments are editable in the right panel. Select a card to rename it, assign a clip, or choose the initial state. Drag cards to arrange the graph. Right-drag to pan, scroll to zoom, and use **Frame** to fit the states in view.

Drag from a state's right port to another state's left port to make a transition. You can also click each port in sequence. Select the connection or its label to set its crossfade duration and optional event. Scripts can set `blendPosition`, request a transition with `travel('State')`, or fire it with `trigger('event')`. Apply and save to keep the graph and card positions.

Use **Play** above the 3D preview to start from the initial state, or select a card and click **Play State**. Select a connection and click **Test Fade** to play its crossfade. The preview briefly plays the source first if it was in a different state. The active state and transition light up on the graph. **Space** pauses or resumes, and **Stop** restores the preview pose. Drag or scroll inside the viewport to change the view, or click **Focus** to frame the animated objects. **Preview** toggles the viewport.

Drag the slider below the 3D preview to pause and scrub in either direction. The readout shows the current and total time in seconds and frames. Frame numbers start at zero and use a 30 fps timeline. While paused, press **Left Arrow** or **Right Arrow** to step one frame. During **Test Fade**, the timeline includes any source lead-in and the destination clip, with the crossfade marked in orange. Transition tests pause at the end of their range. Press **Space** to play from the scrubbed frame, or to replay from the start if the playhead is at the end. A blend state's range uses the longest clip in that state.

The preview uses the draft graph, so you can test changes before applying them. You can change **Blend** while a blend state is playing or paused. Changes to states or transitions stop the preview so you can replay the edited graph. Preview playback uses a scene copy and skips game scripts.

Both workspaces support **Cmd/Ctrl+Z** and **Cmd/Ctrl+Shift+Z** for draft edits. Each **Apply** is one scene undo step. Renaming a clip updates its references in graphs authored in the same scene. Reassign states before deleting a referenced clip or renaming one used by a graph in another scene.

### Skeletons and procedural poses

Use the Inspector transform fields to pose a bone and click **Capture Rest Pose** to set its bind pose. **Skeleton3D** supports named-bone rotation retargeting through `$target->retarget($scene, $source, $boneMap)`, where the optional map pairs source bone names with target names. Add procedural animation with `$skeleton->addModifier($callback)`. The callback receives the scene, skeleton, and frame delta after keyframe playback.

Custom skins can be created in PHP with `Skin3D` and `SkinnedMesh3D`. Supply joint paths relative to a skeleton and one to four weighted influences per mesh vertex in skeleton rest space. The renderer supports up to 48 joints per skin. The importer splits mesh parts that need more joints.

### Tweens

Node scripts can start a scalar or `Vec3` tween with `$game->tween($from, $to, $duration, $apply)`. The callback receives the interpolated value each frame. Start the tween when the triggering event occurs. Tweens accept a `TweenEase` and an optional completion callback. They advance after keyframe animation and end when their scene is switched. Call `cancel()` on the returned tween to stop it early.

```php
use GameEngine\Animation\TweenEase;
use GL\Math\Vec3;

$destination = $node->position + new Vec3(0, 2, 0);
$game->tween($node->position, $destination, 0.5, static function (Vec3 $value) use ($node): void {
    $node->position = $value;
}, TweenEase::EaseInOut);
```

## Debugging and profiling

Use **Project → Toggle Frame Profiler** or **F3** to display CPU update time, render submission time, draw calls, triangle count, node count, PHP memory, and recent frame times. Editor Play shows **Pause**, **Step**, **Profiler**, and **Stop** in the upper left while paused or when the game has cleared its overlays. Use **Tab** to release the pointer in the built-in first-person controller. **F6** pauses or resumes, **F7** advances one 60 Hz update while paused, and **F8** returns to editing. PHP and GLSL editors show syntax or compiler diagnostics through **Check**.

## 3D physics

Choose **+ Add → Static Floor**, then **+ Add → RigidBody3D**. Press **F5** to drop the cube onto the floor. The floor is a `StaticBody3D` you can transform into platforms or walls. Select a rigid body to edit **Mass**, **Gravity Scale**, and **Bounce** under **Physics** in the Inspector. Bounce ranges from 0 to 1. Gravity Scale 0 lets you launch a body without gravity.

Physics runs at 60 ticks per second after the frame callbacks in **Play** and `runtime.php`. Moving bodies use world-aligned boxes with linear motion and contact friction. A meshless box body uses a two-unit cube before transforms. The viewport shows the selected collider. Scripts can set a rigid body's `linearVelocity` using a `GL\Math\Vec3` in world units per second.

Select an imported mesh or model root and click **Add Collision** in the Inspector. **Box** wraps each mesh part in a world-aligned box. **Match Mesh** builds static collision from the original triangles so doors, arches, and gaps remain open. A model root gets a collider on each mesh part. The `Static Collision` children follow the model's transforms and expose collision layers and masks. Use the same Inspector button to switch shape, or delete a collider child to remove it. Adding or changing a model's collision counts as one undo step and is saved with the project.

The starter first-person controller sweeps a player-sized box against solid colliders and slides along walls. Open **Project → Player Controls** and select **Built-in First Person** for scene settings for speed, mouse sensitivity, jumping, and moving a physics body that parents the camera. **Use PHP Scripts** lets the project's scripts drive the camera. The default jump binding is **Space** or the controller's bottom face button. Edit it in **Project → Input Map**.

Use **Project → Scene Gravity** to set the gravity vector in world units per second squared. Each body's **Gravity Scale** multiplies it. Edit **Collision Layer** and **Collision Mask** in the Inspector using 32-bit bitmasks. For example, `1` is the first layer, `2` is the second, and `3` combines both. Solid boxes collide when either body scans the other's layer. An area reports bodies on the layers in its own mask. Solid collision checks sweep boxes throughout each tick to catch fast motion.

Use `$scene->physicsQueries()` to cast rays with `raycast($from, $to)`, sweep `Bounds3D` with `castBox($bounds, $motion)`, or find overlaps with `overlapBox($bounds)`. Queries check box colliders and static triangle surfaces and accept `mask`, `exclude`, and `includeAreas` arguments. A hit exposes `collider`, `fraction`, `position`, and `normal`. For a box cast the returned position is the moving box's center at impact.

Use **Project → Physics Queries** to check the same queries in the editor. Set the origin, cast offset, box half extents, and mask, then click **Test** to see the path and collision result. Selecting a node before opening the tool starts the query at that node and excludes its collider. A rigid body's **Node Tools / Visual Events → Initial Linear Velocity** sets its velocity at the start of Play.

Add an **Area3D** and move or scale its green wireframe so a body passes through it. Select **Trigger Connections** in the Inspector, choose **Body Entered** or **Body Exited**, and click **+ Connect**. Choose a message, audio action, animation clip, or node signal. Click **Apply** and save the project. An emitted node signal passes the overlapping body and source area to the target node's PHP listener.

**FPS Arena** includes a **Doorway Trigger** that displays a message when the player walks in or out. Its collision mask is `2`, which selects the **Player** body.

An Area3D script can also listen directly with `onBodyEntered()` or `onBodyExited()` and query `overlappingBodies()`. Attach this script to an Area3D to display the name of an entering body.

```php
<?php

use GameEngine\Project\ProjectRuntime;
use GameEngine\Scene\Area3D;
use GameEngine\Scene\PhysicsBody3D;

return static function (Area3D $area, ProjectRuntime $game): void {
    static $connected = false;
    if ($connected) {
        return;
    }

    $area->onBodyEntered(static function (PhysicsBody3D $body) use ($game): void {
        $game->scene()->status = $body->name . ' entered';
    });
    $connected = true;
};
```

Save your project to keep the physics nodes and their settings. Play mode simulates a copy of the scene, so stopping restores the editor's poses.

## Scene editing

Click **+ New** in the left **Scenes** sidebar to create an empty scene. Click a scene name to switch to it. Projects save scene objects, meshes, lighting, and cameras. Selection and undo history are kept for the current editor session.

The **Scene Tree** lists the active scene's nodes and their children. Drag a node to the top or bottom edge of another row to place it before or after that node under the same parent. Drop onto the middle of a row to make it a child, or onto the scene root to make it top-level. The insertion line or row highlights green for an allowed drop and red for a blocked drop. Scroll the tree while dragging to reach other nodes, or press **Esc** to cancel. You can also select a node, click **Parent** in the **Inspector**, and click a new parent or the scene root.

Click the arrow beside a parent node to collapse or expand its children. Selecting a hidden node in the viewport expands the branch to reveal it.

Reordering and reparenting keep each branch's local transforms and support undo and redo. Save Project keeps the new hierarchy and order. Use **+ Add → Node3D** to create an empty transform node for grouping. Deleting a parent removes its branch. Undo restores the branch and its relationships.

Open a project to use **FileSystem** below the Scene Tree. Click a folder to browse it, **Up** to go back, or **Refresh** after changing files outside the editor. Drop files or folders from your file manager into **FileSystem** to copy them into the current folder. Drop onto a folder row to copy into that folder. Copying a folder keeps its model, material, and texture files together.

Drag an asset from **FileSystem** into the editor to use it in the scene.

- Drop an **OBJ**, **glTF**, **GLB**, **DAE**, **FBX**, or **BLEND** into a viewport to import it at the grid position under the pointer.
- Drop an **MTL** onto a mesh or its Inspector to assign a material. Choose a material if the file contains several.
- Drop a **PNG**, **JPEG**, **BMP**, **GIF**, or **XCF** onto a mesh to assign its albedo texture.
- Drop a supported **audio file** onto an audio node to replace its stream, or into a viewport to create an audio player.
- Drop a **PHP node script** onto its node to attach the file.

Use the Scene Tree rows or the selected node's Inspector for asset assignments. Save Project keeps the node changes and stores paths to project assets relative to the project folder.

Click a node in the Scene Tree or a visible object in the viewport to select it. Edit local position, rotation in degrees, and scale in the **Inspector**. Press **Enter** to apply a field or **Esc** to cancel. Scroll over either sidebar to browse its contents. Use **X** to collapse a sidebar and its label to reopen it.

Use **+ Add → Import Asset** to browse for a model, material, or XCF texture. Select a mesh before importing a standalone MTL or XCF from the menu. You can also drag files into the viewport from the file manager or the project's **FileSystem** panel.

For OBJ, keep the `.mtl` and image files in the folders referenced by the export, then import the `.obj`. The importer reads `mtllib` and assigns each `usemtl` group its diffuse color and `map_Kd` image using the original UVs. Texture scale, offset, and clamping from the MTL carry through. Multi-material models have one root with editable mesh children. The longest model dimension fits two grid units. Save the project to keep the imported meshes and material settings. The project links to the image files for rendering.

Static glTF 2.0 imports keep authored dimensions and transforms in the mesh geometry under one root node. They support triangle meshes, vertex colors, UVs, and basic material factors. Keep external glTF buffers alongside the asset. Blender can export static models as GLB for this workflow.

COLLADA (**.dae**) and **.fbx** import use the Assimp command-line tool on `PATH`. On macOS, install it with `brew install assimp`. The importer adds meshes and basic materials under one root node and maps external base-color textures using the model's UVs. Rigged COLLADA files also import skinned meshes, bones, and transform clips. Keep image files at their referenced paths, next to the model, or in a nearby **Textures** folder. Save the project to keep the imported meshes for Play and export.

Blender (**.blend**) import uses Blender in the background when the app is installed in **Applications** on macOS or the executable is on `PATH`. Blender imports meshes, armatures, skin weights, and actions. Assimp can read static meshes from older Blender files. If a matching MTL provides a texture for a material with the same name, it fills in a missing Blender texture.

Standalone **.mtl** imports use the diffuse color, texture, and UV settings for the chosen material. **.xcf** imports flatten a GIMP image to a PNG using ImageMagick 7 on `PATH`. On macOS, install it with `brew install imagemagick`. You can also load an XCF from **Edit Material → Load Texture** or reference one from an MTL. Converted and embedded textures are saved in **Imported Textures** and are included in builds.

Use the **Lighting** tab beside **Inspector** to adjust the sun's color, intensity, azimuth, elevation, and specular highlights. **Sky color** tints the procedural sky and the ambient light on objects. The procedural sun follows its azimuth and elevation. Set ambient intensity and ground color, adjust shadow strength and softness, or change exposure in stops. Changes appear in the viewport as you drag. Scroll over the sidebar for more settings. Use **Reset lighting** to restore the defaults.

Under **Lighting → Sky**, click **Load HDR or JPEG** or drop an image on the field. Use a 2:1 equirectangular panorama in Radiance `.hdr`, `.jpg`, or `.jpeg` format for a 360° background. **Clear** restores the procedural sky. Save Project keeps the selection for the scene, and exported builds include the image. HDR skies use PHP-GLFW's floating-point texture support.

Use **W/S** to fly forward or backward and **A/D** to strafe. **Left-drag** in the viewport to look around. Scroll up to zoom in or down to zoom out.

Use **+ Add → Camera** to place a camera aimed at the editor's current target. Select it in the Scene Tree or click its viewport icon, then use the move and rotate gizmos to adjust the shot. **View Cam** looks through the selected camera. **Exit View** returns to the editor camera.

Select a camera, such as **Player View**, and choose **View Effect** in the Inspector. The presets are **Normal**, **Black and White**, **Sepia**, **Static**, **Swirl**, and **PSX**. PSX samples at up to 240 lines and uses 5-bit color with ordered dithering. Use **View Cam** to preview the effect. The game uses the effect on its active camera and draws the HUD over it. Save the project to keep each camera's selection.

PHP gameplay scripts can change the active camera's effect during a run.

```php
use GameEngine\Scene\CameraEffect;

$camera = $game->scene()->activeCamera();
if ($camera !== null) {
    $camera->viewEffect = CameraEffect::Sepia;
}
```

Click **4 Views** to toggle the Perspective, Top, Front, and Right panes. Click a pane to select and transform objects in it. Left-drag empty space in an orthographic pane to pan, and scroll over a pane to zoom it. Camera preview uses the Perspective pane so you can edit the shot from the other views while watching it update.

The bottom-right panel shows the selected object's world position, local rotation in degrees, and local scale. The values update as you drag a gizmo handle. Press **Delete** to remove the selection or click empty space in the viewport to deselect it.

Press **Cmd+Z** to undo adding, importing, deleting, moving, rotating, or scaling an object. Press **Cmd+Shift+Z** to redo the edit. Each imported file and each gizmo drag counts as one edit.

- **Move (1)** lets you drag a colored arrow along a world axis.
- **Rotate (E)** lets you drag a colored ring around a world axis.
- **Scale (R)** lets you drag a colored square along a local axis. Drag the center square up or right to enlarge the object proportionally, or down or left to shrink it.

Use **Grid Snap** in the top bar to move objects in world-space increments. Click the number beside it to choose **0.25**, **0.5**, **1**, or **2** units. **Object Snap** lines up nearby bounding faces while you drag a Move handle, including when you stack objects with the Y handle. Both toggles also apply when you drop a model in the viewport. With both on, a nearby object face takes priority over the grid.

Run `php test1.php` for Cube Collector. Use **WASD** or the **arrow keys** to collect the five smaller cubes and **R** to restart.

## Start a scene

```php
<?php

use GameEngine\Engine;
use GameEngine\Input;
use GameEngine\Scene\Entity;
use GameEngine\Scene\Mesh;
use GameEngine\Scene\Scene;

require __DIR__ . '/vendor/autoload.php';

$scene = new Scene();
$cube = new Entity(Mesh::cube());
$scene->add($cube);

(new Engine())->run($scene, static function (Input $input, float $delta) use ($cube): void {
    $cube->rotation->y = $cube->rotation->y + $delta;
    if ($input->isDown(GLFW_KEY_RIGHT)) {
        $cube->position->x = $cube->position->x + $delta;
    }
}, 'My Game');
```

The update callback receives elapsed time in seconds. Set an entity’s local `position`, `rotation` in radians, and `scale`, or add and remove entities as the game runs. Use `Scene::reparent($child, $parent)` after adding both entities to the scene. A node belongs to one scene at a time. Use `worldPosition()` and `setWorldPosition()` for world-space coordinates. Entities can share a `Mesh`. Use `Mesh::plane()` for a ground plane and pass a tile count to give it a checkerboard pattern. Custom meshes take a flat list of triangle vertices in `x, y, z, r, g, b` order with color components from `0` to `1`.

Set `Scene::$cameraPosition` and `Scene::$cameraTarget` to move the default camera. To use a scene camera, add a `GameEngine\Scene\Camera` to the scene and pass it to `Scene::setActiveCamera()`. Camera field of view is vertical and defaults to 45 degrees. Set `Scene::$showGrid` to `true` to draw the infinite grid at `y = 0`. `Input::wasPressed()` detects a fresh press for one update, and `Scene::$status` draws a short ASCII label at the bottom left.

Composer provides compatibility aliases for the original `GameEngine\...` class names used by existing game scripts.

## Game UI

### Build a 2D overlay in the editor

Use **Project → Overlay Theme** to edit the authored controls' colors, corner radius, and text pixel size. The CanvasLayer editor previews the scene's theme.

Choose **+ Add → CanvasLayer**, then select **Edit 2D Overlay** in the Inspector. Use **+ Add Control** to place panels, labels, buttons, progress bars, checkboxes, and sliders. Drag controls in the preview and resize them with the lower-right handle. Use the properties on the right to set text, position, size, and viewport anchors. Controls lower in the list draw in front. Use **Apply** and save the project to keep the overlay.

For a menu, turn **Menu Input** on. The visible layer releases the mouse and suspends the built-in first-person controller while the scene keeps running. Set a button's **Action** to **Hide This Layer**, **Quit Game**, or **Switch to** a scene. A button also emits the layer's `pressed` signal with the control name. Checkboxes and sliders emit `changed` with the control name and new value. Scripts can show a layer again with `$layer->visible = true`.

For gameplay stats, leave **Menu Input** off and give each label or progress bar a name. For example, name a label `Timer` and add this PHP script to the CanvasLayer to show elapsed time. Assign a progress bar's `value` from your game state using the range `0` to `1`.

```php
<?php

use GameEngine\Input;
use GameEngine\Project\ProjectRuntime;
use GameEngine\Scene\CanvasLayer;
use GameEngine\UI\Label;

return static function (CanvasLayer $layer, ProjectRuntime $game, Input $input, float $deltaTime): void {
    static $elapsed = 0.0;
    $elapsed += $deltaTime;
    $timer = $layer->control('Timer');
    if ($timer instanceof Label) {
        $timer->text = sprintf('Time %.1f s', $elapsed);
    }
};
```

Overlays run in editor **Play**, standalone runtime, and new exports. A visible overlay takes the place of the default FPS counter. Press **F3** for the profiler or **F8** to return to editing.

### Add controls from PHP

The project runtime also exposes a screen-space overlay through `$game->ui()`. Add `Label`, `Button`, `CheckBox`, `Slider`, or `ProgressBar` controls from PHP. Create controls once and update their properties from gameplay. Sliders and progress bars use values from `0` to `1`. Projects can change colors through `$game->ui()->theme` and subclass `Control` to draw and handle pointer input for a custom widget.

Use `Layout::at($x, $y, $width, $height)` for a fixed rectangle. For a responsive control, pass normalized `[left, top, right, bottom]` anchors and the corresponding pixel offsets to `Layout`. This example adds a button 16 pixels from the right and 20 pixels from the bottom.

```php
use GameEngine\UI\Button;
use GameEngine\UI\Layout;

$game->ui()->add(new Button(new Layout([1, 1, 1, 1], [-176, -56, -16, -20]), 'Continue', static function () use ($game): void {
    $game->switchScene('Next Scene');
}));
```

In a first-person project, release the mouse to interact with a HUD. Game scripts can check `$input->isUiPointerCaptured()` before handling pointer actions and `$input->isGameplayInputBlocked()` to respect Menu Input in a custom controller. Programmatically added controls belong to the running project. Call `remove()` or `clear()` to replace them when moving between scenes.
