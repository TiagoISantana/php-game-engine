# Feature coverage

This checklist tracks the Godot-style features available in this engine and the scope of their implementations. [Usage and controls](README.md)

## 3D development

| Feature | Current support |
| --- | --- |
| MeshInstance3D | Editor nodes, PHP construction, shared mesh resources, and project persistence. |
| Procedural mesh generation | Visual generators for cubes, tiled planes, and terrain. PHP accepts custom triangle buffers and height samples. |
| GridMap level creation | Missing. |
| CSG modeling tools | Missing. |
| Terrain | Heightfield meshes with optional matching static triangle collision. |
| 3D cameras and multiple camera systems | Selectable game camera, editor camera preview, four editor views, and a renderer that accepts multiple viewports. |
| Directional, omni, and spot lights | Editable light nodes with direct shading, plus an environment sun and ambient light. |
| Real-time shadows | Environment sun shadow map. Scene light nodes currently provide unshadowed lighting. |
| SSR, SSAO, and SSIL | Per-viewport screen-space reflections, ambient occlusion, and indirect lighting with adjustable strengths and world-space ranges. |
| SDFGI | One diffuse bounce from a cached 32³ signed distance field of nearby geometry, with material color and emission. |
| Reflection probes | Missing. The renderer has sky and screen-space reflections. |
| Decals | Missing. |
| Fog and volumetric effects | Screen-space distance fog. Volumetric fog and lighting are missing. |
| Physical materials | Albedo color and image textures, roughness, metallic response, emission, and custom shaders. |
| Normal and displacement mapping | Missing. |
| Skeletal meshes | Weighted 3D skinning with up to 48 joints per skin. |
| Blend shapes | Missing. |
| Level of Detail | Camera-distance mesh swaps edited in Inspector Node Tools or configured in PHP. |
| Occlusion culling | Missing. |
| Frustum culling | Per-viewport mesh bounds tests, including skinned bounds. |
| Visibility ranges | Editable camera-distance bounds for mesh instances. |
| 3D navigation | Missing. |
| glTF, COLLADA, and FBX importing | Triangle meshes, transforms, UVs, and basic materials. COLLADA imports weighted skeletons and transform clips through Assimp. |
| Blender integration | Blender imports `.blend` meshes, armatures, skin weights, and actions. Assimp can read static geometry from older Blender files. |

## 3D physics

| Feature | Current support |
| --- | --- |
| Collision layers and masks | Editable bitmasks for solid bodies and trigger areas. |
| Collision detection | World-aligned box contacts, static triangle mesh surfaces, and trigger overlap signals. The Inspector can add either static shape to imported meshes. |
| Continuous collision detection | Swept box tests against boxes and static triangles for linear solid body movement. |
| Physics interpolation | Missing. |
| Vehicle physics, soft bodies, ragdolls, and physical joints | Missing. |
| Gravity customization | Scene gravity vector and per-body gravity scale. |
| Physics queries and shape casting | Editor tests and PHP APIs for ray casts, box casts, and overlaps against scene colliders. |

## Animation

| Feature | Current support |
| --- | --- |
| AnimationPlayer and AnimationTree | Visual timeline and node graph with scrub, preview, and frame stepping. |
| AnimationStateMachine | Directed clip and blend states in AnimationTree, with timed transitions and event triggers. |
| Animation blending and blend spaces | Crossfades and one-dimensional blend spaces. |
| Animation libraries | Clips are stored on AnimationPlayer. Shared animation library resources are missing. |
| Skeleton3D and Skeleton2D | Skeleton3D and weighted skinning are available. Skeleton2D is missing. |
| Bone attachments | Parent a node to a Bone3D to follow its animated pose. |
| Inverse kinematics | Missing. |
| Animation retargeting | Named-bone rotation retargeting for 3D skeletons via Visual Events or PHP. |
| Blend shapes | Missing. |
| Animation callbacks | Runtime clip-finished and state-changed signals. Keyed callback tracks are missing. |
| Property animation | Position, rotation, and scale keyframes. Other scalar and vector properties can use scripted tweens. |
| Audio synchronization | Missing. |
| Procedural animation | Skeleton modifiers and PHP callbacks. |
| Tween animations | Visual transform tweens with durations, easing, and completion signals. Runtime scalar and vector tweens are also available in PHP. |
| Movie Maker mode | Missing. |

## Audio

| Feature | Current support |
| --- | --- |
| AudioStreamPlayer, AudioStreamPlayer2D, and AudioStreamPlayer3D | File assignment in the Inspector, autoplay, looping, volume, pitch scale, and PHP playback controls. |
| Audio formats | MP3, AAC, Ogg, WAV, and FLAC, plus M4A, Opus, AIFF, and CAF. FFmpeg handles files the native reader cannot decode. |
| Audio buses and dynamic mixing | Project-level Master and custom routes with volume, mute, and solo. |
| Positional audio and stereo | Viewport-relative 2D and camera-relative 3D panning and attenuation. The non-spatial player preserves stereo files. |
| Doppler, 5.1 and 7.1 output, recording, and capture | Missing. |
| Bus effects | Reverb, echo, chorus, compression, equalization, distortion, and independent pitch shifting are missing. |

## Game UI

| Feature | Current support |
| --- | --- |
| Panels, buttons, labels, checkboxes, sliders, and progress bars | Persistent CanvasLayer controls with a visual editor and a PHP API for live values. |
| Custom themes and controls | Scene overlay theme editor for colors, corner radius, and text size. PHP supports custom controls for drawing and pointer input. |
| Responsive layouts, anchors, and margins | Viewport-relative anchors and pixel offsets. |
| Rich text, text inputs, radio buttons, and dropdown menus | Missing in the game UI. |
| Scroll, tab, and split containers | Missing in the game UI. |
| Game menus | Compose screen overlays with buttons that emit signals, hide the layer, switch scenes, or quit. |
| Popups, tooltips, tree views, item lists, grids, and layout containers | Missing in the game UI. |
| Fonts and icons | Game controls use the built-in bitmap font. Custom fonts and icons are missing. |
| UI animations | Scripts can tween control values. Dedicated UI animation authoring is missing. |
| Drag and drop | Sliders track pointer drags. Drag-and-drop data exchange between controls is missing. |
