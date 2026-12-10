// Prints a Playground blueprint for one test run.
// Usage: node make-blueprint.mjs <wordpress.org plugin slug | "none">
import fs from "node:fs";

const seo = process.argv[2] ?? "none";
const here = new URL(".", import.meta.url);
const read = (f) => fs.readFileSync(new URL(f, here), "utf8");

const blueprint = {
  $schema: "https://playground.wordpress.net/blueprint-schema.json",
  preferredVersions: { php: process.env.PLAYGROUND_PHP || "8.3", wp: process.env.PLAYGROUND_WP || "latest" },
  // Application passwords need HTTPS unless the site says it is a local one.
  constants: { WP_ENVIRONMENT_TYPE: "local" },
  ...(seo === "none" ? {} : { plugins: [seo] }),
  steps: [
    { step: "writeFile", path: "/wordpress/wp-content/mu-plugins/seo-hub-test.php", data: read("mu-plugin.php") },
    { step: "activatePlugin", pluginPath: "seo-hub-connector/seo-hub-connector.php" },
    { step: "runPHP", code: read("setup.php") },
  ],
};
process.stdout.write(JSON.stringify(blueprint, null, 2));
