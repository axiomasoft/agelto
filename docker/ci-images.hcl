variable "IMAGE_TAG" {
  default = "ci"
}
variable "SOURCE_SHA" {
  default = ""
}
variable "VENDOR_LOCK_SHA" {
  default = ""
}
variable "SAVE_CACHE" {
  default = "false"
}

group "default" {
  targets = ["php", "postgres"]
}

target "php" {
  matrix = {
    stage = ["application", "doctor", "worker-prepare"]
  }
  name = stage
  context = "."
  dockerfile = "docker/php/Dockerfile"
  target = stage
  args = {
    SOURCE_SHA = SOURCE_SHA
    VENDOR_LOCK_SHA = VENDOR_LOCK_SHA
  }
  tags = [format("agelto/%s:%s", stage == "application" ? "app" : stage, IMAGE_TAG)]
  cache-from = [format("type=gha,scope=prod-%s", stage)]
  cache-to = SAVE_CACHE == "true" ? [format("type=gha,scope=prod-%s,mode=min", stage)] : []
}

target "postgres" {
  context = "docker/postgres"
  args = {
    SOURCE_SHA = SOURCE_SHA
  }
  tags = [format("agelto/postgres:%s", IMAGE_TAG)]
  cache-from = ["type=gha,scope=prod-postgres"]
  cache-to = SAVE_CACHE == "true" ? ["type=gha,scope=prod-postgres,mode=min"] : []
}
