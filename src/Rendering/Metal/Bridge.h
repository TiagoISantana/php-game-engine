void *pge_metal_create(const char *shader, char *error, unsigned int errorSize);
void pge_metal_destroy(void *renderer);
void *pge_metal_mesh(void *renderer, const char *vertices, const char *uvs, unsigned int count, unsigned int stride);
void *pge_metal_texture(void *renderer, const char *pixels, unsigned int width, unsigned int height, int mode);
void *pge_metal_material(void *renderer, const char *shader);
void pge_metal_release(void *resource);

int pge_metal_begin(void *renderer, unsigned int width, unsigned int height, int exportDepth, char *error, unsigned int errorSize);
void pge_metal_begin_shadows(void *renderer);
int pge_metal_sdf_upload(void *renderer, const char *distance, const char *surfaces, unsigned int size, unsigned int probes);
void pge_metal_sdf_bake(void *renderer, const char *uniforms, unsigned int face);
void pge_metal_begin_scene(void *renderer);
void pge_metal_view(void *renderer, unsigned int x, unsigned int y, unsigned int width, unsigned int height, const char *uniforms, float time);
void pge_metal_draw(void *renderer, void *mesh, void *texture, void *material, const char *uniforms, const char *joints, unsigned int jointCount);
void pge_metal_sky(void *renderer, void *primary, int primaryMode, void *blend, int blendMode, float weight);
void pge_metal_background(void *renderer, int grid);
int pge_metal_finish(void *renderer, char *error, unsigned int errorSize);
unsigned int pge_metal_output(void *renderer, int depth);
void pge_metal_mark_presented(void *renderer);
