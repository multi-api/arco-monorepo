// Arco's viewer-request CloudFront function for the routes of HTTP functions served through the domain (DomainStack).
// It is appended to viewer-request.js, whose handler it renames to arcoWebHandler, so both do the same host and query
// string work. The function origin cannot see the viewer's address: origin request policies cannot forward every viewer
// header except Host together with CloudFront-Viewer-Address, so the address travels as x-arco-viewer-address.
function handler(event) {
  // Always overwritten: a value the viewer sent is never trusted.
  event.request.headers['x-arco-viewer-address'] = { value: event.viewer.ip };
  return arcoWebHandler(event);
}
