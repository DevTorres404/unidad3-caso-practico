import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

// Copies fixture source files only. Does not bootstrap Laravel or connect to any service.
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..");
const dataset = fs.readFileSync(path.join(root, "database/demo/ticketing-demo.json"));
const helper = fs.readFileSync(path.join(root, "database/demo/DemoDataset.php"));
JSON.parse(dataset.toString());
for (const service of ["events-service", "availability-service", "bookings-service", "payments-service"]) {
  const base = path.join(root, "services", service, "database/seeders");
  fs.mkdirSync(path.join(base, "data"), {recursive:true});
  fs.mkdirSync(path.join(base, "Support"), {recursive:true});
  fs.writeFileSync(path.join(base, "data/ticketing-demo.json"), dataset);
  fs.writeFileSync(path.join(base, "Support/DemoDataset.php"), helper);
}
