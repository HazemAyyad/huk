import axios from "axios";
window.axios = axios;

window.axios.defaults.headers.common["X-Requested-With"] = "XMLHttpRequest";

const legacyBase = document.querySelector('meta[name="haq-legacy-base-url"]')?.content;
if (legacyBase) {
    __webpack_public_path__ = `${legacyBase.replace(/\/$/, "")}/`;
    window.axios.interceptors.request.use((request) => {
        if (request.url?.startsWith("/") && !request.url.startsWith("//")) {
            request.url = `${legacyBase.replace(/\/$/, "")}${request.url}`;
        }
        return request;
    });
    window.axios.defaults.headers.common["X-CSRF-TOKEN"] = document.querySelector('meta[name="csrf-token"]')?.content;
}
// axios.defaults.withCredentials = true;
// axios.defaults.headers.common["X-CSRF-TOKEN"] = document
//     .querySelector('meta[name="csrf-token"]')
//     .getAttribute("content");
