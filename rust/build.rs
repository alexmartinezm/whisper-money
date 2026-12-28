fn main() {
    println!("cargo::rerun-if-changed=database/migrations");
    // The schema dump is embedded in the binary (see `src/app.rs`).
    println!("cargo::rerun-if-changed=database/schema");
}
