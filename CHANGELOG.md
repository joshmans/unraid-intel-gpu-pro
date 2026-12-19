# Intel GPU Pro

## 2026.12.18

First release.

- **Live readings** in **Settings > Utilities > Intel GPU Pro**: how busy each engine is (Render/3D, Video, VideoEnhance, Blitter, Compute), the clock, temperature, fan, power, how much of the time the GPU is asleep, and the PCIe link. Works with the `i915` and `xe` drivers, for Arc cards and for the graphics built into a CPU.
- **A Dashboard tile** with GPU, Video, temperature and power rings, and the three biggest users of the GPU. It is meant to replace the Intel part of GPU Statistics; it can be switched off.
- **Who is using the GPU**: every process with the GPU open, grouped by Docker container (or "server" for programs outside Docker), with its load per engine and its GPU memory.
- **Docker helper**: lists your Plex, Jellyfin, Emby, Tdarr, Frigate, Immich and similar containers, tells you what to switch on inside each one, and adds `/dev/dri` to its template in one click. The template is backed up first, and Undo puts it back. Nothing is recreated for you; you press Apply in the Docker tab.
- **Includes `intel_gpu_top`**, built from the upstream igt-gpu-tools release, so no separate plugin is needed. It sits in the plugin's own folder and does not touch `/usr/bin`.
- **At boot** it loads the Intel graphics driver if nothing has (naming newer GPUs to the driver with `force_probe`), and makes the GPU's device files usable by containers that do not run as root. Both can be switched off.
- It reads only while a page that shows it is open. There is no background process.
- Works on Unraid 7.2 and newer.
