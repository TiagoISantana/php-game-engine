#include <metal_stdlib>
using namespace metal;

struct ViewUniforms {
    float4x4 inverseViewProjection, lightViewProjection;
    float4 eyeAndAxis, sunAndDistance, sunLightAndSpecular, skyLightAndExposure, groundLightAndStrength;
    float4 skyAndSoftness, volumeMin, volumeMax, flags;
    float4 sdfOriginCell, sdfSettings;
    float4 lightPosition[16], lightDirection[16], lightColor[16];
    float4 lightBlockerInfo, lightBlockerRows[24 * 3];
    float lightBlockerMasks[24];
    float4 rayShadow;
};

struct DrawUniforms {
    float4x4 model, transform;
    float4 albedo, settings, uv, minimum, size;
};

struct SurfaceVertex {
    float4 clip [[position]];
    float3 color, world, local;
    float2 uv;
};

float4 metalClip(float4 clip) {
    clip.z = 0.5 * (clip.z + clip.w);
    return clip;
}

vertex SurfaceVertex meshVertex(uint id [[vertex_id]], const device float *vertices [[buffer(0)]],
    const device packed_float2 *texcoords [[buffer(1)]], constant DrawUniforms &draw [[buffer(2)]],
    constant float4x4 *joints [[buffer(3)]], constant uint &stride [[buffer(4)]]) {
    const device float *v = vertices + id * stride;
    float4 position = float4(v[0], v[1], v[2], 1);
    if (draw.size.w > 0.0) {
        uint4 indices = uint4(v[6], v[7], v[8], v[9]);
        float4 weights = float4(v[10], v[11], v[12], v[13]);
        if (dot(weights, float4(1)) > 0.0) {
            position = (joints[indices.x] * position) * weights.x + (joints[indices.y] * position) * weights.y
                + (joints[indices.z] * position) * weights.z + (joints[indices.w] * position) * weights.w;
        }
    }
    return {metalClip(draw.transform * position), float3(v[3], v[4], v[5]), (draw.model * position).xyz,
        float3(v[0], v[1], v[2]), draw.settings.w > 0.0 ? float2(texcoords[id]) : float2(0)};
}

float3 toneMap(float3 hdr) {
    float3 mapped = (hdr * (2.51 * hdr + 0.03)) / (hdr * (2.43 * hdr + 0.59) + 0.14);
    return pow(clamp(mapped, 0.0, 1.0), float3(1.0 / 2.2));
}

float3 normalized(float3 v) {
    return v / max(length(v), 0.0001);
}

bool insideVolume(float3 world, constant ViewUniforms &view) {
    return view.volumeMin.w > 0.0 && all(world >= view.volumeMin.xyz) && all(world <= view.volumeMax.xyz);
}

bool localLightBlocked(float3 start, float3 end, uint light, constant ViewUniforms &view) {
    uint bit = 1u << light;
    for (uint i = 0; i < uint(view.lightBlockerInfo.x); ++i) {
        if ((uint(view.lightBlockerMasks[i]) & bit) == 0u) continue;
        float4 x = view.lightBlockerRows[i * 3];
        float4 y = view.lightBlockerRows[i * 3 + 1];
        float4 z = view.lightBlockerRows[i * 3 + 2];
        float3 origin = float3(dot(x, float4(start, 1)), dot(y, float4(start, 1)), dot(z, float4(start, 1)));
        float3 delta = float3(dot(x.xyz, end - start), dot(y.xyz, end - start), dot(z.xyz, end - start));
        float3 inverse = select(float3(-1), float3(1), delta >= 0.0) / max(abs(delta), float3(0.000001));
        float3 a = (-1.0 - origin) * inverse, b = (1.0 - origin) * inverse;
        float3 entry = min(a, b), exit = max(a, b);
        if (max(0.0f, max(entry.x, max(entry.y, entry.z))) < min(1.0f, min(exit.x, min(exit.y, exit.z)))) return true;
    }
    return false;
}

/* PGE_RAY_SHADOWS */

float3 localLights(float3 world, float3 normal, float3 eye, float3 albedo, float3 specular, float exponent,
    bool indoors, constant ViewUniforms &view, bool trace RAY_PARAMS) {
    float3 result = 0;
    float traceStrength = trace && view.rayShadow.x > 0.0
        ? view.rayShadow.x * (1.0 - smoothstep(view.rayShadow.y * 0.85, view.rayShadow.y, distance(world, view.eyeAndAxis.xyz))) : 0.0;
    for (uint i = 0; i < uint(view.flags.y); ++i) {
        float4 color = view.lightColor[i];
        float4 position = view.lightPosition[i];
        float4 direction = view.lightDirection[i];
        float kind = color.w;
        if (kind >= 4) {
            if (!indoors) continue;
            kind -= 4;
        }
        float3 toward = -direction.xyz;
        float attenuation = 1;
        if (kind > 0) {
            float3 offset = position.xyz - world;
            float squaredDistance = dot(offset, offset);
            if (squaredDistance >= position.w * position.w) continue;
            float distance = sqrt(squaredDistance);
            float edge = 1 - distance / position.w;
            attenuation = edge * edge / (1 + squaredDistance);
            toward = offset / max(distance, 0.0001);
            if (kind > 1) {
                float cone = dot(-toward, direction.xyz);
                attenuation *= smoothstep(direction.w, mix(direction.w, 1.0f, 0.2f), cone);
            }
        }
        float diffuse = max(0.0f, dot(normal, toward));
        if (diffuse <= 0 || attenuation <= 0) continue;
        if (kind > 0.0) {
            if (traceStrength > 0.0 && (uint(view.rayShadow.z) & (1u << i)) != 0u) {
                if (rayShadowBlocked(world + normal * 0.004, position.xyz, int(view.rayShadow.w) RAY_ARGS)) {
                    attenuation *= 1.0 - traceStrength;
                    if (attenuation <= 0) continue;
                }
            } else if (view.lightBlockerInfo.x > 0.0
                && localLightBlocked(world + toward * min(0.008f, distance(position.xyz, world) * 0.5f), position.xyz, i, view)) continue;
        }
        float glint = pow(max(0.0f, dot(normal, normalized(toward + eye))), exponent);
        result += color.rgb * attenuation * diffuse * (albedo + glint * specular);
    }
    return result;
}

float sunlightVisibility(float3 world, float diffuse, constant ViewUniforms &view, depth2d<float> shadow, bool soft = true) {
    if (view.flags.z <= 0 || diffuse <= 0.0) return 1;
    float strength = view.groundLightAndStrength.w;
    if (view.sunAndDistance.w > 0.0) {
        float far = view.sunAndDistance.w;
        float depth = distance(world, view.eyeAndAxis.xyz);
        if (depth >= far) return 1;
        strength *= 1 - smoothstep(0.8 * far, far, depth);
    }
    float3 uv = (view.lightViewProjection * float4(world, 1)).xyz * 0.5 + 0.5;
    if (any(uv < 0) || any(uv > 1)) return 1;
    uv.y = 1 - uv.y;
    uv.z -= mix(0.00022f, 0.00006f, diffuse);
    constexpr sampler compare(coord::normalized, address::clamp_to_edge, filter::linear, compare_func::less_equal);
    if (!soft || view.skyAndSoftness.w <= 0.0) {
        return mix(1.0f, shadow.sample_compare(compare, uv.xy, uv.z, level(0.0)), strength);
    }
    float spacing = view.skyAndSoftness.w * 4.0 / float(shadow.get_width());
    float result = 0;
    for (int y = -1; y <= 1; ++y) {
        for (int x = -1; x <= 1; ++x) {
            result += shadow.sample_compare(compare, uv.xy + float2(x, y) * spacing, uv.z, level(0.0));
        }
    }
    return mix(1.0f, result / 9.0, strength);
}

constexpr sampler sdfLinear(coord::normalized, address::clamp_to_edge, filter::linear);

bool sdfContains(float3 point, float size) {
    return all(point >= 0.0) && all(point < size);
}

bool sdfTrace(texture3d<float> field, float3 start, float3 ray, float size, thread float3 &hit, thread float &travelled) {
    travelled = 0.45;
    for (int step = 0; step < 20; ++step) {
        hit = start + ray * travelled;
        if (!sdfContains(hit, size) || travelled > size * 0.5) break;
        float distance = field.sample(sdfLinear, hit / size, level(0.0)).a;
        if (distance < 0.18) return true;
        travelled += max(0.22f, distance * 0.72f);
    }
    return false;
}

constant float3 sdfAxes[6] = {float3(1, 0, 0), float3(-1, 0, 0), float3(0, 1, 0),
    float3(0, -1, 0), float3(0, 0, 1), float3(0, 0, -1)};

kernel void bakeSdfgi(uint3 cell [[thread_position_in_grid]], constant ViewUniforms &view [[buffer(0)]],
    constant uint &face [[buffer(1)]], texture3d<float> field [[texture(0)]],
    texture3d<float, access::read> surfaces [[texture(1)]], depth2d<float> shadow [[texture(2)]],
    texture3d<float, access::write> irradiance [[texture(3)]]) {
    uint probes = irradiance.get_width();
    if (any(cell >= probes)) return;
    float size = float(field.get_width());
    float3 normal = sdfAxes[face];
    float3 tangent = cross(abs(normal.y) < 0.9 ? float3(0, 1, 0) : float3(1, 0, 0), normal);
    float3 bitangent = cross(normal, tangent);
    float3 start = (float3(cell) + 0.5) * (size / float(probes)) + normal * 0.65;
    float3 bounce = 0;
    for (int i = 0; i < 4; ++i) {
        float2 signs = float2(i == 1 || i == 2 ? -1.0 : 1.0, i >= 2 ? -1.0 : 1.0);
        float3 ray = normalize(normal * 0.66 + (tangent * signs.x + bitangent * signs.y) * 0.70710678);
        float3 hit;
        float travelled;
        if (!sdfTrace(field, start, ray, size, hit, travelled)) continue;
        uint3 voxel = uint3(hit);
        float4 surface = surfaces.read(voxel);
        float3 albedo = field.read(voxel).rgb;
        float3 facing = dot(surface.xyz, ray) > 0.0 ? -surface.xyz : surface.xyz;
        float3 world = view.sdfOriginCell.xyz + hit * view.sdfOriginCell.w;
        float lambert = max(0.0f, dot(facing, view.sunAndDistance.xyz));
        bool indoors = insideVolume(world, view);
        float3 incoming = albedo * (mix(view.groundLightAndStrength.xyz, view.skyLightAndExposure.xyz, facing.y * 0.5 + 0.5) * 0.4
            + view.sunLightAndSpecular.xyz * lambert * sunlightVisibility(world, lambert, view, shadow, false) + surface.w)
            + localLights(world, facing, -ray, albedo, float3(0), 1.0, indoors, view, false, nullptr, nullptr);
        float distance = travelled * view.sdfOriginCell.w;
        bounce += incoming * (indoors ? view.volumeMax.w : 1.0) / (1.0 + distance * distance * 0.16);
    }
    irradiance.write(float4(bounce * 0.25, 1.0), cell + uint3(0, 0, face * probes));
}

float3 sampleSdfgi(texture3d<float> irradiance, float3 world, float3 normal, constant ViewUniforms &view) {
    if (view.sdfSettings.x <= 0.0) return 0;
    float3 point = (world - view.sdfOriginCell.xyz) / view.sdfOriginCell.w;
    float size = view.sdfSettings.y;
    if (!sdfContains(point, size)) return 0;
    float3 margin = min(point, size - point);
    float fade = smoothstep(1.0f, 5.0f, min(margin.x, min(margin.y, margin.z)));
    if (fade <= 0.0) return 0;

    float probes = float(irradiance.get_width());
    float3 uv = (clamp((point + normal * 0.8) * (probes / size) - 0.5, 0.0, probes - 1.0) + 0.5)
        / float3(probes, probes, probes * 6.0);
    float3 weights = abs(normal);
    float3 bounce = 0;
    if (weights.x > 0.001) bounce += weights.x * irradiance.sample(sdfLinear, uv + float3(0, 0, normal.x < 0.0 ? 1.0 / 6.0 : 0.0)).rgb;
    if (weights.y > 0.001) bounce += weights.y * irradiance.sample(sdfLinear, uv + float3(0, 0, normal.y < 0.0 ? 3.0 / 6.0 : 2.0 / 6.0)).rgb;
    if (weights.z > 0.001) bounce += weights.z * irradiance.sample(sdfLinear, uv + float3(0, 0, normal.z < 0.0 ? 5.0 / 6.0 : 4.0 / 6.0)).rgb;
    return bounce * (view.sdfSettings.x * fade / max(dot(weights, float3(1.0)), 0.001));
}

float3 shade(float3 color, float3 world, float3 normal, float3 material, bool useMaterial,
    constant ViewUniforms &view, depth2d<float> shadow, float3 bounce RAY_PARAMS) {
    float3 base = pow(clamp(color, 0.0, 1.0), float3(2.2));
    if (view.flags.x <= 0.0 && view.flags.y <= 0.0) {
        return useMaterial && material.z > 0 ? toneMap(base * (1 + material.z)) : color;
    }
    float roughness = material.x, metallic = material.y, emission = material.z;
    float3 sun = view.sunAndDistance.xyz;
    float3 sunLight = view.sunLightAndSpecular.xyz;
    float specular = view.sunLightAndSpecular.w;
    float3 sky = view.skyLightAndExposure.xyz;
    float3 ground = view.groundLightAndStrength.xyz;
    float3 eye = normalized(view.eyeAndAxis.xyz - world);
    float lambert = max(0.0f, dot(normal, sun));
    float lit = sunlightVisibility(world, lambert, view, shadow) * lambert;
    float3 ambient = mix(ground, sky, normal.y * 0.5 + 0.5) + bounce;
    bool indoors = insideVolume(world, view);
    float3 hdr;
    if (useMaterial) {
        float3 halfway = normalized(sun + eye + float3(0, 0.0001, 0));
        float horizon = mix(reflect(-eye, normal).y * 0.5 + 0.5, 0.5, roughness);
        float3 f0 = mix(float3(0.04), base, metallic);
        float3 fresnel = f0 + (1 - f0) * pow(1 - saturate(dot(normal, eye)), 5.0);
        float exponent = mix(128.0f, 4.0f, roughness);
        float highlight = pow(max(0.0f, dot(normal, halfway)), exponent);
        float3 diffuse = base * (1 - metallic) * (ambient + sunLight * lit);
        float3 reflection = fresnel * (mix(ground, sky, horizon) + sunLight * highlight * lit * (0.2 + specular));
        hdr = diffuse + reflection + base * emission + localLights(world, normal, eye, base * (1 - metallic),
            fresnel * (0.2 + specular), exponent, indoors, view, true RAY_ARGS);
    } else {
        float highlight = pow(max(0.0f, dot(normal, normalized(sun + eye))), 48.0) * specular;
        hdr = base * (ambient + sunLight * lit) + sunLight * highlight * lit
            + localLights(world, normal, eye, base, float3(specular), 48, indoors, view, true RAY_ARGS);
    }
    return toneMap(hdr * exp2(view.skyLightAndExposure.w) * (indoors ? view.volumeMax.w : 1.0));
}

float2 boxUV(float3 local, bool frontFacing, constant DrawUniforms &draw) {
    float3 point = (local - draw.minimum.xyz) / max(draw.size.xyz, float3(0.000001));
    float3 normal = -cross(dfdx(local), dfdy(local)) * (frontFacing ? 1.0 : -1.0);
    float3 axis = abs(normal);
    if (axis.x > axis.y && axis.x > axis.z) return float2(normal.x > 0 ? 1 - point.z : point.z, point.y);
    if (axis.y > axis.z) return float2(point.x, normal.y > 0 ? 1 - point.z : point.z);
    return float2(normal.z > 0 ? point.x : 1 - point.x, point.y);
}

// GLSL modulo uses floor division, including for negative positions.
template<typename T, typename U> T glslMod(T x, U y) { return x - y * floor(x / y); }
template<typename T> T glslDdy(T x) { return -dfdy(x); }

/* PGE_SURFACE_BEGIN */
float3 surface(float3 albedo, float3 world, float3 normal, float time) {
    return albedo;
}
/* PGE_SURFACE_END */

fragment float4 surfaceFragment(SurfaceVertex in [[stage_in]], bool frontFacing [[front_facing]],
    constant ViewUniforms &view [[buffer(0)]], constant DrawUniforms &draw [[buffer(1)]],
    constant float &time [[buffer(3)]], const device float4 *rayMeshes [[buffer(4)]], const device float4 *rayInstances [[buffer(5)]],
    texture2d<float> albedo [[texture(0)]], depth2d<float> shadow [[texture(1)]], texture3d<float> irradiance [[texture(4)]]) {
    bool material = draw.albedo.w > 0;
    float3 color = material ? draw.albedo.rgb : in.color;
    if (material && draw.minimum.w > 0) {
        constexpr sampler repeat(coord::normalized, address::repeat, filter::linear, mip_filter::linear);
        constexpr sampler clampUV(coord::normalized, address::clamp_to_edge, filter::linear, mip_filter::linear);
        float2 uv = draw.settings.w > 0 ? in.uv : boxUV(in.local, frontFacing, draw);
        uv = uv * draw.uv.xy + draw.uv.zw;
        color *= (draw.minimum.w > 1 ? albedo.sample(clampUV, uv) : albedo.sample(repeat, uv)).rgb;
    }
    float3 normal = normalized(-cross(dfdx(in.world), dfdy(in.world)));
    if (material) color = surface(color, in.world, normal, time);
    float gloss = 1.0 - draw.settings.x;
    float reflectance = (0.04 + 0.96 * draw.settings.y) * gloss * gloss;
    float3 bounce = sampleSdfgi(irradiance, in.world, normal, view);
    return float4(shade(color, in.world, normal, draw.settings.xyz, material, view, shadow, bounce RAY_ARGS),
        view.flags.w > 0 ? (material ? reflectance : 0.0) : 1.0);
}

struct ViewRay {
    float4 clip [[position]];
    float3 nearPoint, farPoint;
};

constant float2 corners[] = {float2(-1, -1), float2(3, -1), float2(-1, 3)};

ViewRay backgroundRay(uint id, constant ViewUniforms &view, bool grid) {
    float2 clip = corners[id];
    float4 nearWorld = view.inverseViewProjection * float4(clip, -1, 1);
    float4 farWorld = view.inverseViewProjection * float4(clip, 1, 1);
    float z = 1.0;
    if (grid) {
        int axis = int(view.eyeAndAxis.w) & 3;
        float4 plane = float4(view.inverseViewProjection[0][axis], view.inverseViewProjection[1][axis],
            view.inverseViewProjection[2][axis], view.inverseViewProjection[3][axis]);
        if (abs(plane.z) < 1e-12) return {float4(2, 2, 2, 1), float3(0), float3(0)};
        z = -(dot(plane.xy, clip) + plane.w) / plane.z;
    }
    return {metalClip(float4(clip, z, 1)), nearWorld.xyz / nearWorld.w, farWorld.xyz / farWorld.w};
}

vertex ViewRay skyVertex(uint id [[vertex_id]], constant ViewUniforms &view [[buffer(0)]]) {
    return backgroundRay(id, view, false);
}

vertex ViewRay gridVertex(uint id [[vertex_id]], constant ViewUniforms &view [[buffer(0)]]) {
    return backgroundRay(id, view, true);
}

float3 shadeSky(texture2d<float> image, int mode, float3 ray, constant ViewUniforms &view) {
    if (mode != 0) {
        constexpr sampler panorama(coord::normalized, s_address::repeat, t_address::clamp_to_edge, filter::linear);
        const float pi = 3.14159265359;
        float longitude = dot(ray.xz, ray.xz) > 1e-10 ? atan2(ray.z, ray.x) : 0.0;
        float2 uv = float2(0.5 + longitude / (2 * pi), 0.5 + asin(clamp(ray.y, -1.0, 1.0)) / pi);
        float3 radiance = image.sample(panorama, uv).rgb * exp2(view.skyLightAndExposure.w);
        if (mode == 2) return toneMap(min(radiance, float3(10000.0)));
        float3 srgb = mix(12.92 * radiance, 1.055 * pow(radiance, float3(1.0 / 2.4)) - 0.055,
            step(float3(0.0031308), radiance));
        return saturate(srgb);
    }
    float3 sky = pow(clamp(view.skyAndSoftness.xyz, 0.0, 1.0), float3(2.2));
    float brightness = dot(sky, float3(0.2126, 0.7152, 0.0722));
    float3 horizon = mix(sky, float3(brightness), 0.35) * 1.08;
    float3 zenith = pow(sky, float3(1.65)) * 0.43;
    float elevation = 1 - exp(-8 * max(ray.y, 0.0f));
    float3 atmosphere = mix(horizon, zenith, elevation);
    atmosphere = mix(atmosphere, sky * 0.07, smoothstep(0.0f, 0.18f, -ray.y));
    float alignment = max(0.0f, dot(ray, view.sunAndDistance.xyz));
    float halo = 0.16 * pow(alignment, 64.0);
    float disk = smoothstep(cos(0.01308997f), cos(0.00872665f), alignment);
    return toneMap((atmosphere + view.sunLightAndSpecular.xyz * (halo + 3 * disk)) * exp2(view.skyLightAndExposure.w));
}

fragment float4 skyFragment(ViewRay in [[stage_in]], constant ViewUniforms &view [[buffer(0)]],
    constant float4 &settings [[buffer(2)]], texture2d<float> primary [[texture(2)]], texture2d<float> blend [[texture(3)]]) {
    float3 ray = normalized(in.farPoint - in.nearPoint);
    float3 sky = shadeSky(primary, int(settings.x), ray, view);
    if (settings.z > 0) {
        sky = mix(sky, shadeSky(blend, int(settings.y), ray, view), settings.z);
    }
    return float4(sky, 1);
}

float gridLine(float2 coordinate, float2 pixelSize) {
    float2 distanceToLine = abs(fract(coordinate + 0.5) - 0.5) / pixelSize;
    float2 coverage = 1 - smoothstep(float2(0), float2(1), distanceToLine);
    float2 visible = 1 - smoothstep(float2(0.14), float2(0.42), pixelSize);
    return max(coverage.x * visible.x, coverage.y * visible.y);
}

fragment float4 gridFragment(ViewRay in [[stage_in]], constant ViewUniforms &view [[buffer(0)]], depth2d<float> shadow [[texture(1)]],
    const device float4 *rayMeshes [[buffer(4)]], const device float4 *rayInstances [[buffer(5)]]) {
    int axis = int(view.eyeAndAxis.w) & 3;
    bool ortho = view.eyeAndAxis.w >= 4.0;
    float3 ray = in.farPoint - in.nearPoint;
    float step = ray[axis];
    float t = saturate(-in.nearPoint[axis] / copysign(max(abs(step), 0.00001f), step));
    float3 world = in.nearPoint + t * ray;
    float2 coord = axis == 0 ? world.zy : axis == 1 ? world.xz : world.xy;
    float2 pixel = max(fwidth(coord), float2(0.00001));
    float minor = gridLine(coord, pixel) * (ortho ? 1.0 : 1.0 - smoothstep(0.14f, 0.35f, t));
    float major = gridLine(coord * 0.1, pixel * 0.1);
    float column = 1 - smoothstep(0.35f, 1.25f, abs(coord.x) / pixel.x);
    float row = 1 - smoothstep(0.35f, 1.25f, abs(coord.y) / pixel.y);
    float4 color = float4(mix(float3(0.36, 0.39, 0.42), float3(0.54, 0.56, 0.60), major), max(minor * 0.55, major * 0.72));
    float4 red = float4(0.76, 0.25, 0.25, 0.88), green = float4(0.24, 0.68, 0.39, 0.88), blue = float4(0.24, 0.46, 0.82, 0.88);
    color = mix(color, axis == 0 ? blue : red, row);
    color = mix(color, axis == 1 ? blue : green, column);
    float fade = ortho ? 1.0 : 1.0 - smoothstep(0.20f, 0.82f, t);
    if (!ortho && view.flags.x > 0.0) {
        float3 ground = shade(float3(0.16, 0.19, 0.24), world, float3(0, 1, 0), float3(0), false, view, shadow, float3(0) RAY_ARGS);
        return float4(mix(ground, color.rgb, color.a), fade);
    }
    return float4(color.rgb, color.a * fade);
}

vertex float4 triangleVertex(uint id [[vertex_id]]) {
    return float4(corners[id], 0, 1);
}

fragment float4 depthFragment(float4 position [[position]], depth2d<float, access::read> depth [[texture(0)]]) {
    uint value = uint(round(saturate(depth.read(uint2(position.xy))) * 16777215.0));
    return float4(float3((value >> 16) & 255, (value >> 8) & 255, value & 255) / 255.0, 1);
}
