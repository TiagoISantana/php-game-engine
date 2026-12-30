#import <Foundation/Foundation.h>
#import <Metal/Metal.h>
#import <IOSurface/IOSurface.h>
#import <OpenGL/gl3.h>
#import <OpenGL/OpenGL.h>
#import <OpenGL/CGLIOSurface.h>
#import <simd/simd.h>
#include "Bridge.h"

typedef struct {
    matrix_float4x4 inverseViewProjection, lightViewProjection;
    simd_float4 eyeAndAxis, sunAndDistance, sunLightAndSpecular, skyLightAndExposure, groundLightAndStrength;
    simd_float4 skyAndSoftness, volumeMin, volumeMax, flags;
    simd_float4 sdfOriginCell, sdfSettings;
    simd_float4 lightPosition[16], lightDirection[16], lightColor[16];
    simd_float4 lightBlockerInfo, lightBlockerRows[24 * 3];
    float lightBlockerMasks[24];
    simd_float4 rayShadow;
} ViewUniforms;

typedef struct {
    matrix_float4x4 model, transform;
    simd_float4 albedo, settings, uv, minimum, size;
} DrawUniforms;

_Static_assert(sizeof(ViewUniforms) == 2352, "Metal view uniform ABI");
_Static_assert(sizeof(DrawUniforms) == 208, "Metal draw uniform ABI");

@interface PGMetalMesh : NSObject
@property id<MTLBuffer> vertices;
@property id<MTLBuffer> uvs;
@property unsigned count;
@property unsigned stride;
@end
@implementation PGMetalMesh
@end

@interface PGMetalRenderer : NSObject {
@public
    ViewUniforms viewUniforms;
    GLuint output[2];
    GLsync presented;
}
@property id<MTLDevice> device;
@property id<MTLCommandQueue> queue;
@property id<MTLRenderPipelineState> surface, shadow, sky, grid, depthOutput;
@property id<MTLComputePipelineState> sdfBake;
@property id<MTLDepthStencilState> opaqueDepth, skyTest, gridTest;
@property id<MTLTexture> white, shadowMap, color, depth, convertedDepth;
@property id<MTLTexture> sdfField, sdfSurfaces, sdfActive, sdfPending, sdfEmpty;
@property id<MTLBuffer> rayMeshes, rayInstances, rayEmpty;
@property id<MTLCommandBuffer> frame;
@property id<MTLRenderCommandEncoder> encoder;
@property unsigned width, height;
@property BOOL exportDepth, drawingShadows;
@end
@implementation PGMetalRenderer
@end

static int fail(char *error, unsigned size, NSString *message)
{
    if (size > 0) {
        snprintf(error, size, "%s", (message ?: @"Unknown Metal error.").UTF8String);
    }
    return 0;
}

static id<MTLRenderPipelineState> pipeline(id<MTLDevice> device, id<MTLLibrary> library, NSString *vertex,
    NSString *fragment, BOOL useDepth, BOOL blend, NSError **error)
{
    MTLRenderPipelineDescriptor *descriptor = [MTLRenderPipelineDescriptor new];
    descriptor.label = vertex;
    descriptor.vertexFunction = [library newFunctionWithName:vertex];
    if (fragment) {
        descriptor.fragmentFunction = [library newFunctionWithName:fragment];
        MTLRenderPipelineColorAttachmentDescriptor *color = descriptor.colorAttachments[0];
        color.pixelFormat = MTLPixelFormatBGRA8Unorm;
        if (blend) {
            color.blendingEnabled = YES;
            color.sourceRGBBlendFactor = MTLBlendFactorSourceAlpha;
            color.destinationRGBBlendFactor = MTLBlendFactorOneMinusSourceAlpha;
            color.sourceAlphaBlendFactor = MTLBlendFactorSourceAlpha;
            color.destinationAlphaBlendFactor = MTLBlendFactorOneMinusSourceAlpha;
        }
    }
    if (useDepth) {
        descriptor.depthAttachmentPixelFormat = MTLPixelFormatDepth32Float;
    }
    return [device newRenderPipelineStateWithDescriptor:descriptor error:error];
}

static id<MTLDepthStencilState> depthState(id<MTLDevice> device, MTLCompareFunction comparison, BOOL write)
{
    MTLDepthStencilDescriptor *descriptor = [MTLDepthStencilDescriptor new];
    descriptor.depthCompareFunction = comparison;
    descriptor.depthWriteEnabled = write;
    return [device newDepthStencilStateWithDescriptor:descriptor];
}

static id<MTLTexture> depthTexture(id<MTLDevice> device, unsigned width, unsigned height)
{
    MTLTextureDescriptor *descriptor = [MTLTextureDescriptor texture2DDescriptorWithPixelFormat:MTLPixelFormatDepth32Float
        width:width height:height mipmapped:NO];
    descriptor.storageMode = MTLStorageModePrivate;
    descriptor.usage = MTLTextureUsageRenderTarget | MTLTextureUsageShaderRead;
    return [device newTextureWithDescriptor:descriptor];
}

static id<MTLTexture> sdfTexture(id<MTLDevice> device, unsigned size, unsigned depth, BOOL upload)
{
    MTLTextureDescriptor *descriptor = [MTLTextureDescriptor new];
    descriptor.textureType = MTLTextureType3D;
    descriptor.pixelFormat = MTLPixelFormatRGBA16Float;
    descriptor.width = descriptor.height = size;
    descriptor.depth = depth;
    descriptor.storageMode = upload ? (device.hasUnifiedMemory ? MTLStorageModeShared : MTLStorageModeManaged)
        : MTLStorageModePrivate;
    descriptor.usage = MTLTextureUsageShaderRead | (upload ? 0 : MTLTextureUsageShaderWrite);
    return [device newTextureWithDescriptor:descriptor];
}

static id<MTLTexture> sharedTexture(id<MTLDevice> device, unsigned width, unsigned height, GLuint *output)
{
    NSDictionary *properties = @{
        (__bridge NSString *)kIOSurfaceWidth: @(width),
        (__bridge NSString *)kIOSurfaceHeight: @(height),
        (__bridge NSString *)kIOSurfaceBytesPerElement: @4,
        (__bridge NSString *)kIOSurfaceBytesPerRow: @(IOSurfaceAlignProperty(kIOSurfaceBytesPerRow, (size_t)width * 4)),
        (__bridge NSString *)kIOSurfacePixelFormat: @(0x42475241)
    };
    IOSurfaceRef surface = IOSurfaceCreate((__bridge CFDictionaryRef)properties);
    if (!surface) {
        return nil;
    }
    MTLTextureDescriptor *descriptor = [MTLTextureDescriptor texture2DDescriptorWithPixelFormat:MTLPixelFormatBGRA8Unorm
        width:width height:height mipmapped:NO];
    descriptor.storageMode = device.hasUnifiedMemory ? MTLStorageModeShared : MTLStorageModeManaged;
    descriptor.usage = MTLTextureUsageRenderTarget;
    id<MTLTexture> texture = [device newTextureWithDescriptor:descriptor iosurface:surface plane:0];

    GLuint name = 0;
    if (texture) {
        glActiveTexture(GL_TEXTURE0);
        glGenTextures(1, &name);
        glBindTexture(GL_TEXTURE_RECTANGLE, name);
        CGLError result = CGLTexImageIOSurface2D(CGLGetCurrentContext(), GL_TEXTURE_RECTANGLE, GL_RGBA8,
            (GLsizei)width, (GLsizei)height, GL_BGRA, GL_UNSIGNED_INT_8_8_8_8_REV, surface, 0);
        glTexParameteri(GL_TEXTURE_RECTANGLE, GL_TEXTURE_MIN_FILTER, GL_NEAREST);
        glTexParameteri(GL_TEXTURE_RECTANGLE, GL_TEXTURE_MAG_FILTER, GL_NEAREST);
        glBindTexture(GL_TEXTURE_RECTANGLE, 0);
        if (result != kCGLNoError) {
            glDeleteTextures(1, &name);
            name = 0;
            texture = nil;
        }
    }
    CFRelease(surface);
    *output = name;
    return texture;
}

void *pge_metal_create(const char *shader, char *error, unsigned size)
{
    @autoreleasepool {
        PGMetalRenderer *renderer = [PGMetalRenderer new];
        renderer.device = MTLCreateSystemDefaultDevice();
        if (!renderer.device || !CGLGetCurrentContext()) {
            fail(error, size, @"Metal requires a compatible GPU and the engine window.");
            return NULL;
        }
        renderer.queue = [renderer.device newCommandQueue];
        NSError *failure = nil;
        id<MTLLibrary> library = [renderer.device newLibraryWithSource:[NSString stringWithUTF8String:shader]
            options:nil error:&failure];
        if (!renderer.queue || !library) {
            fail(error, size, failure.localizedDescription);
            return NULL;
        }
        renderer.surface = pipeline(renderer.device, library, @"meshVertex", @"surfaceFragment", YES, NO, &failure);
        renderer.shadow = pipeline(renderer.device, library, @"meshVertex", nil, YES, NO, &failure);
        renderer.sky = pipeline(renderer.device, library, @"skyVertex", @"skyFragment", YES, NO, &failure);
        renderer.grid = pipeline(renderer.device, library, @"gridVertex", @"gridFragment", YES, YES, &failure);
        renderer.depthOutput = pipeline(renderer.device, library, @"triangleVertex", @"depthFragment", NO, NO, &failure);
        renderer.sdfBake = [renderer.device newComputePipelineStateWithFunction:[library newFunctionWithName:@"bakeSdfgi"] error:&failure];
        if (!renderer.surface || !renderer.shadow || !renderer.sky || !renderer.grid || !renderer.depthOutput || !renderer.sdfBake) {
            fail(error, size, failure.localizedDescription);
            return NULL;
        }
        renderer.opaqueDepth = depthState(renderer.device, MTLCompareFunctionLess, YES);
        renderer.skyTest = depthState(renderer.device, MTLCompareFunctionLessEqual, NO);
        renderer.gridTest = depthState(renderer.device, MTLCompareFunctionLess, NO);
        renderer.shadowMap = depthTexture(renderer.device, 2048, 2048);
        renderer.sdfEmpty = sdfTexture(renderer.device, 1, 1, NO);
        simd_float4 empty = {0, 0, 0, 0};
        renderer.rayEmpty = [renderer.device newBufferWithBytes:&empty length:sizeof(empty) options:MTLResourceStorageModeShared];
        const char white[] = {(char)255, (char)255, (char)255, (char)255};
        renderer.white = CFBridgingRelease(pge_metal_texture((__bridge void *)renderer, white, 1, 1, 0));
        if (!renderer.shadowMap || !renderer.white || !renderer.sdfEmpty || !renderer.rayEmpty) {
            fail(error, size, @"Could not allocate Metal resources.");
            return NULL;
        }
        return (__bridge_retained void *)renderer;
    }
}

static BOOL waitForPresentation(PGMetalRenderer *renderer)
{
    if (!renderer->presented) {
        return YES;
    }
    GLenum state = glClientWaitSync(renderer->presented, GL_SYNC_FLUSH_COMMANDS_BIT, GL_TIMEOUT_IGNORED);
    glDeleteSync(renderer->presented);
    renderer->presented = NULL;
    return state == GL_ALREADY_SIGNALED || state == GL_CONDITION_SATISFIED;
}

void pge_metal_destroy(void *handle)
{
    @autoreleasepool {
        PGMetalRenderer *renderer = CFBridgingRelease(handle);
        waitForPresentation(renderer);
        glDeleteTextures(2, renderer->output);
        [renderer.encoder endEncoding];
    }
}

void *pge_metal_mesh(void *handle, const char *vertices, const char *uvs, unsigned count, unsigned stride)
{
    @autoreleasepool {
        PGMetalRenderer *renderer = (__bridge PGMetalRenderer *)handle;
        PGMetalMesh *mesh = [PGMetalMesh new];
        mesh.count = count;
        mesh.stride = stride;
        mesh.vertices = [renderer.device newBufferWithBytes:vertices length:(NSUInteger)count * stride * sizeof(float)
            options:MTLResourceStorageModeShared];
        mesh.uvs = uvs ? [renderer.device newBufferWithBytes:uvs length:(NSUInteger)count * 2 * sizeof(float)
            options:MTLResourceStorageModeShared] : mesh.vertices;
        return mesh.vertices && mesh.uvs ? (__bridge_retained void *)mesh : NULL;
    }
}

void *pge_metal_texture(void *handle, const char *pixels, unsigned width, unsigned height, int mode)
{
    @autoreleasepool {
        PGMetalRenderer *renderer = (__bridge PGMetalRenderer *)handle;
        BOOL mipmapped = mode == 0 && (width > 1 || height > 1);
        MTLPixelFormat format = mode == 2 ? MTLPixelFormatRGBA16Float
            : (mode == 1 ? MTLPixelFormatRGBA8Unorm_sRGB : MTLPixelFormatRGBA8Unorm);
        MTLTextureDescriptor *descriptor = [MTLTextureDescriptor texture2DDescriptorWithPixelFormat:format
            width:width height:height mipmapped:mipmapped];
        descriptor.storageMode = renderer.device.hasUnifiedMemory ? MTLStorageModeShared : MTLStorageModeManaged;
        id<MTLTexture> texture = [renderer.device newTextureWithDescriptor:descriptor];
        if (!texture) {
            return NULL;
        }
        MTLRegion region = MTLRegionMake2D(0, 0, width, height);
        if (mode == 2) {
            NSUInteger count = (NSUInteger)width * height;
            NSMutableData *data = [NSMutableData dataWithLength:count * 4 * sizeof(_Float16)];
            if (!data) {
                return NULL;
            }
            _Float16 *rgb = data.mutableBytes;
            const float *source = (const float *)pixels;
            for (NSUInteger i = 0; i < count; ++i) {
                rgb[i * 4] = (_Float16)source[i * 3];
                rgb[i * 4 + 1] = (_Float16)source[i * 3 + 1];
                rgb[i * 4 + 2] = (_Float16)source[i * 3 + 2];
                rgb[i * 4 + 3] = 1.0;
            }
            [texture replaceRegion:region mipmapLevel:0 withBytes:rgb bytesPerRow:width * 4 * sizeof(_Float16)];
        } else {
            [texture replaceRegion:region mipmapLevel:0 withBytes:pixels bytesPerRow:width * 4];
        }
        if (mipmapped) {
            id<MTLCommandBuffer> upload = [renderer.queue commandBuffer];
            id<MTLBlitCommandEncoder> blit = [upload blitCommandEncoder];
            [blit generateMipmapsForTexture:texture];
            [blit endEncoding];
            [upload commit];
        }
        return (__bridge_retained void *)texture;
    }
}

void pge_metal_release(void *resource)
{
    (void)CFBridgingRelease(resource);
}

void *pge_metal_material(void *handle, const char *shader)
{
    @autoreleasepool {
        PGMetalRenderer *renderer = (__bridge PGMetalRenderer *)handle;
        id<MTLLibrary> library = [renderer.device newLibraryWithSource:[NSString stringWithUTF8String:shader] options:nil error:nil];
        if (!library) {
            return NULL;
        }
        id<MTLRenderPipelineState> result = pipeline(renderer.device, library, @"meshVertex", @"surfaceFragment", YES, NO, NULL);
        return (__bridge_retained void *)result;
    }
}

int pge_metal_begin(void *handle, unsigned width, unsigned height, int exportDepth, char *error, unsigned size)
{
    @autoreleasepool {
        PGMetalRenderer *renderer = (__bridge PGMetalRenderer *)handle;
        if (!waitForPresentation(renderer)) {
            return fail(error, size, @"The Metal output could not be synchronized with the window.");
        }
        if (renderer.width != width || renderer.height != height || renderer.exportDepth != (exportDepth != 0)) {
            glDeleteTextures(2, renderer->output);
            renderer->output[0] = renderer->output[1] = 0;
            renderer.color = sharedTexture(renderer.device, width, height, &renderer->output[0]);
            renderer.depth = depthTexture(renderer.device, width, height);
            renderer.convertedDepth = exportDepth ? sharedTexture(renderer.device, width, height, &renderer->output[1]) : nil;
            if (!renderer.color || !renderer.depth || (exportDepth && !renderer.convertedDepth)) {
                return fail(error, size, @"Could not allocate shared Metal framebuffers.");
            }
            renderer.width = width;
            renderer.height = height;
            renderer.exportDepth = exportDepth != 0;
        }
        renderer.frame = [renderer.queue commandBuffer];
        return renderer.frame ? 1 : fail(error, size, @"Could not begin a Metal frame.");
    }
}

static MTLRenderPassDescriptor *renderPass(id<MTLTexture> color, id<MTLTexture> depth, BOOL saveDepth)
{
    MTLRenderPassDescriptor *pass = [MTLRenderPassDescriptor renderPassDescriptor];
    if (color) {
        pass.colorAttachments[0].texture = color;
        pass.colorAttachments[0].loadAction = MTLLoadActionClear;
        pass.colorAttachments[0].storeAction = MTLStoreActionStore;
        pass.colorAttachments[0].clearColor = MTLClearColorMake(0.055, 0.071, 0.10, 1.0);
    }
    if (depth) {
        pass.depthAttachment.texture = depth;
        pass.depthAttachment.loadAction = MTLLoadActionClear;
        pass.depthAttachment.storeAction = saveDepth ? MTLStoreActionStore : MTLStoreActionDontCare;
        pass.depthAttachment.clearDepth = 1.0;
    }
    return pass;
}

void pge_metal_begin_shadows(void *handle)
{
    @autoreleasepool {
        PGMetalRenderer *renderer = (__bridge PGMetalRenderer *)handle;
        renderer.drawingShadows = YES;
        renderer.encoder = [renderer.frame renderCommandEncoderWithDescriptor:renderPass(nil, renderer.shadowMap, YES)];
        [renderer.encoder setRenderPipelineState:renderer.shadow];
        [renderer.encoder setDepthStencilState:renderer.opaqueDepth];
        [renderer.encoder setDepthBias:0.000002f slopeScale:1.5f clamp:0.0f];
    }
}

static void uploadSdfTexture(id<MTLTexture> texture, const char *source, NSMutableData *buffer, unsigned size)
{
    _Float16 *components = buffer.mutableBytes;
    const float *values = (const float *)source;
    NSUInteger count = (NSUInteger)size * size * size * 4;
    for (NSUInteger i = 0; i < count; ++i) {
        components[i] = (_Float16)values[i];
    }
    NSUInteger rowBytes = size * 4 * sizeof(_Float16);
    [texture replaceRegion:MTLRegionMake3D(0, 0, 0, size, size, size) mipmapLevel:0 slice:0
        withBytes:components bytesPerRow:rowBytes bytesPerImage:rowBytes * size];
}

int pge_metal_sdf_upload(void *handle, const char *distance, const char *surfaces, unsigned size, unsigned probes)
{
    @autoreleasepool {
        PGMetalRenderer *renderer = (__bridge PGMetalRenderer *)handle;
        if (!renderer.sdfField) {
            id<MTLTexture> field = sdfTexture(renderer.device, size, size, YES);
            id<MTLTexture> material = sdfTexture(renderer.device, size, size, YES);
            id<MTLTexture> active = sdfTexture(renderer.device, probes, probes * 6, NO);
            id<MTLTexture> pending = sdfTexture(renderer.device, probes, probes * 6, NO);
            if (!field || !material || !active || !pending) {
                return 0;
            }
            renderer.sdfField = field;
            renderer.sdfSurfaces = material;
            renderer.sdfActive = active;
            renderer.sdfPending = pending;
        }
        NSMutableData *buffer = [NSMutableData dataWithLength:(NSUInteger)size * size * size * 4 * sizeof(_Float16)];
        if (!buffer) {
            return 0;
        }
        uploadSdfTexture(renderer.sdfField, distance, buffer, size);
        uploadSdfTexture(renderer.sdfSurfaces, surfaces, buffer, size);
        return 1;
    }
}

void pge_metal_sdf_bake(void *handle, const char *uniforms, unsigned face)
{
    @autoreleasepool {
        PGMetalRenderer *renderer = (__bridge PGMetalRenderer *)handle;
        [renderer.encoder endEncoding];
        renderer.encoder = nil;
        id<MTLComputeCommandEncoder> compute = [renderer.frame computeCommandEncoder];
        compute.label = @"SDFGI probe face";
        [compute setComputePipelineState:renderer.sdfBake];
        [compute setBytes:uniforms length:sizeof(ViewUniforms) atIndex:0];
        [compute setBytes:&face length:sizeof(face) atIndex:1];
        [compute setTexture:renderer.sdfField atIndex:0];
        [compute setTexture:renderer.sdfSurfaces atIndex:1];
        [compute setTexture:renderer.shadowMap atIndex:2];
        [compute setTexture:renderer.sdfPending atIndex:3];
        NSUInteger probes = renderer.sdfPending.width;
        MTLSize threads = MTLSizeMake(8, 4, 2);
        [compute dispatchThreadgroups:MTLSizeMake((probes + 7) / 8, (probes + 3) / 4, (probes + 1) / 2)
            threadsPerThreadgroup:threads];
        [compute endEncoding];
        if (face == 5) {
            id<MTLTexture> previous = renderer.sdfActive;
            renderer.sdfActive = renderer.sdfPending;
            renderer.sdfPending = previous;
        }
    }
}

int pge_metal_ray_upload(void *handle, int instances, const char *bytes, unsigned length)
{
    @autoreleasepool {
        PGMetalRenderer *renderer = (__bridge PGMetalRenderer *)handle;
        id<MTLBuffer> buffer = length == 0 ? nil
            : [renderer.device newBufferWithBytes:bytes length:length options:MTLResourceStorageModeShared];
        if (length > 0 && !buffer) return 0;
        if (instances) {
            renderer.rayInstances = buffer;
        } else {
            renderer.rayMeshes = buffer;
        }
        return 1;
    }
}

void pge_metal_begin_scene(void *handle)
{
    @autoreleasepool {
        PGMetalRenderer *renderer = (__bridge PGMetalRenderer *)handle;
        [renderer.encoder endEncoding];
        renderer.drawingShadows = NO;
        renderer.encoder = [renderer.frame renderCommandEncoderWithDescriptor:renderPass(renderer.color, renderer.depth, renderer.exportDepth)];
        [renderer.encoder setFrontFacingWinding:MTLWindingCounterClockwise];
    }
}

void pge_metal_view(void *handle, unsigned x, unsigned y, unsigned width, unsigned height, const char *uniforms, float time)
{
    PGMetalRenderer *renderer = (__bridge PGMetalRenderer *)handle;
    memcpy(&renderer->viewUniforms, uniforms, sizeof(renderer->viewUniforms));
    [renderer.encoder setViewport:(MTLViewport){x, y, width, height, 0.0, 1.0}];
    [renderer.encoder setFragmentBytes:&renderer->viewUniforms length:sizeof(renderer->viewUniforms) atIndex:0];
    [renderer.encoder setFragmentBytes:&time length:sizeof(time) atIndex:3];
    [renderer.encoder setFragmentBuffer:renderer.rayMeshes ?: renderer.rayEmpty offset:0 atIndex:4];
    [renderer.encoder setFragmentBuffer:renderer.rayInstances ?: renderer.rayEmpty offset:0 atIndex:5];
    [renderer.encoder setFragmentTexture:renderer.shadowMap atIndex:1];
    [renderer.encoder setFragmentTexture:renderer.sdfActive ?: renderer.sdfEmpty atIndex:4];
}

void pge_metal_draw(void *handle, void *meshHandle, void *texture, void *material, const char *uniforms, const char *joints, unsigned jointCount)
{
    PGMetalRenderer *renderer = (__bridge PGMetalRenderer *)handle;
    PGMetalMesh *mesh = (__bridge PGMetalMesh *)meshHandle;
    id<MTLRenderCommandEncoder> encoder = renderer.encoder;
    if (!renderer.drawingShadows) {
        [encoder setRenderPipelineState:(__bridge id<MTLRenderPipelineState>)material ?: renderer.surface];
        [encoder setDepthStencilState:renderer.opaqueDepth];
        [encoder setFragmentBytes:uniforms length:sizeof(DrawUniforms) atIndex:1];
        [encoder setFragmentTexture:(__bridge id<MTLTexture>)texture ?: renderer.white atIndex:0];
    }
    [encoder setVertexBuffer:mesh.vertices offset:0 atIndex:0];
    [encoder setVertexBuffer:mesh.uvs offset:0 atIndex:1];
    [encoder setVertexBytes:uniforms length:sizeof(DrawUniforms) atIndex:2];
    [encoder setVertexBytes:jointCount ? (const void *)joints : &matrix_identity_float4x4
        length:sizeof(matrix_float4x4) * (jointCount ?: 1) atIndex:3];
    unsigned stride = mesh.stride;
    [encoder setVertexBytes:&stride length:sizeof(stride) atIndex:4];
    [encoder drawPrimitives:MTLPrimitiveTypeTriangle vertexStart:0 vertexCount:mesh.count];
}

void pge_metal_sky(void *handle, void *primary, int primaryMode, void *blend, int blendMode, float weight)
{
    PGMetalRenderer *renderer = (__bridge PGMetalRenderer *)handle;
    simd_float4 settings = {primaryMode, blendMode, weight, 0};
    [renderer.encoder setFragmentBytes:&settings length:sizeof(settings) atIndex:2];
    [renderer.encoder setFragmentTexture:(__bridge id<MTLTexture>)primary ?: renderer.white atIndex:2];
    [renderer.encoder setFragmentTexture:(__bridge id<MTLTexture>)blend ?: renderer.white atIndex:3];
}

void pge_metal_background(void *handle, int grid)
{
    PGMetalRenderer *renderer = (__bridge PGMetalRenderer *)handle;
    [renderer.encoder setRenderPipelineState:grid ? renderer.grid : renderer.sky];
    [renderer.encoder setDepthStencilState:grid ? renderer.gridTest : renderer.skyTest];
    [renderer.encoder setVertexBytes:&renderer->viewUniforms length:sizeof(renderer->viewUniforms) atIndex:0];
    [renderer.encoder drawPrimitives:MTLPrimitiveTypeTriangle vertexStart:0 vertexCount:3];
}

int pge_metal_finish(void *handle, char *error, unsigned size)
{
    @autoreleasepool {
        PGMetalRenderer *renderer = (__bridge PGMetalRenderer *)handle;
        [renderer.encoder endEncoding];
        renderer.encoder = nil;
        if (renderer.exportDepth) {
            id<MTLRenderCommandEncoder> copy = [renderer.frame renderCommandEncoderWithDescriptor:renderPass(renderer.convertedDepth, nil, NO)];
            [copy setRenderPipelineState:renderer.depthOutput];
            [copy setFragmentTexture:renderer.depth atIndex:0];
            [copy drawPrimitives:MTLPrimitiveTypeTriangle vertexStart:0 vertexCount:3];
            [copy endEncoding];
        }
        if (!renderer.device.hasUnifiedMemory) {
            id<MTLBlitCommandEncoder> sync = [renderer.frame blitCommandEncoder];
            [sync synchronizeResource:renderer.color];
            if (renderer.exportDepth) {
                [sync synchronizeResource:renderer.convertedDepth];
            }
            [sync endEncoding];
        }
        [renderer.frame commit];
        [renderer.frame waitUntilCompleted];
        NSError *failure = renderer.frame.error;
        renderer.frame = nil;
        return failure ? fail(error, size, failure.localizedDescription) : 1;
    }
}

unsigned pge_metal_output(void *handle, int depth)
{
    return ((__bridge PGMetalRenderer *)handle)->output[depth != 0];
}

void pge_metal_mark_presented(void *handle)
{
    ((__bridge PGMetalRenderer *)handle)->presented = glFenceSync(GL_SYNC_GPU_COMMANDS_COMPLETE, 0);
}
