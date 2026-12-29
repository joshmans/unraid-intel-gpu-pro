# Intel GPU Pro

## 2026.12.29

- **Show every Intel GPU.** With two or more GPUs (for example an Arc card and the processor's graphics), a new setting shows each one on the Dashboard tile and on the plugin's page. It is off by default.

## 2026.12.28

- The Plugins page now shows the plugin as Intel GPU Pro instead of intel-gpu-pro.

## 2026.12.24

- **New setting: Let other plugins use intel_gpu_top** (off by default). GPU Statistics and other plugins run `intel_gpu_top` by name and could not find the copy bundled here, so without the separate Intel GPU TOP plugin they showed "Vendor utility not found". The setting adds a link at `/usr/bin/intel_gpu_top`. It never replaces a copy that is already there, and turning it off or removing this plugin takes only its own link away.

## 2026.12.19

- **The package no longer touches system folders.** The first release also stored entries for `/usr`, `/usr/local`, `/usr/local/emhttp` and `/usr/local/emhttp/plugins`, owned by the build machine's user id (1001), so installing it changed who owns those folders on the server. The package now holds only the plugin's own folder, owned by root, and the build refuses to produce one that holds anything else. If you installed 2026.12.18, those folders stay owned by 1001 until the next reboot (Unraid rebuilds them at boot), or you can run `chown root:root /usr /usr/local /usr/local/emhttp /usr/local/emhttp/plugins` once.
- The reading cache moved from `/tmp/intel-gpu-pro` to `/var/run/intel-gpu-pro`, so a local user can no longer create that folder first and have the plugin write into it as root.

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
